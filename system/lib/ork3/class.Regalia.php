<?php

/**
 * Regalia: Regalia Preferences, the measurement and style profile a player
 * keeps for regalia makers. This class holds all of the feature's SQL; the
 * fields and length units are in RegaliaCatalog.
 *
 * save() is the only way a player writes a profile (a merge moves one), and
 * only its owner, while not a Legend, may call it. It returns
 * ['Status' => 0], or Status 1 for a bad request (with the offending input in
 * 'Field' when one value is at fault) and 3 for not authorized, with the
 * reason in 'Error'.
 *
 * A measurement is stored in centimetres and shown in the profile's unit.
 * Changing the unit rewrites no value. Text is stored as typed, so whoever
 * prints it escapes it.
 *
 * startup.php instantiates every class in this directory, so Ork3::$Lib->regalia
 * exists. What keeps these methods, which take a caller uid and not a token, off
 * the JSON gateway is the explicit class list in orkservice/Json/index.php, where
 * Regalia must never be added. Callers reach it through Model_Regalia.
 */
class Regalia
{
    /** The longest text value, in characters. */
    public const MAX_TEXT_CHARS = 500;

    private const DEFAULT_SILHOUETTE = 'straight';

    private const DEFAULT_UNIT = 'in';

    private const UNITS = ['in', 'cm'];

    /** An assignment that still grants: not ended and not expired. */
    private const OPEN = 'ended_at IS NULL AND expires_at > NOW()';

    /**
     * The regalia_status values that finish a court line's regalia, as an SQL
     * list: Complete and Not Needed (Court::trackingStatusDefinitions()
     * 'finished'). Neither leaves anything to make, so neither gives access.
     */
    private const FINISHED = Court::REGALIA_COMPLETE . ', ' . Court::REGALIA_NOT_NEEDED;

    /**
     * Save the owner's profile. Only the keys present are touched; a field sent
     * as '' is deleted. Lengths parse in 'Unit' when it is sent, else in the
     * stored unit. A value that matches the stored one is left alone, so its
     * "updated" date holds. One bad value and nothing is written.
     *
     * @param array{Silhouette?: string, Unit?: string, Fields?: array<string, string>} $input
     * @return array{Status: int, Error?: string, Field?: string}
     */
    public static function save(int $uid, int $playerId, array $input): array
    {
        if ($uid <= 0 || $uid !== $playerId) {
            return self::refuse(3, 'Only the player can change their regalia profile.');
        }

        return self::transaction($playerId, function () use ($playerId, $input): array {
            // Under the player's row lock, so a conversion cannot slip in between.
            if ((int) (self::mundaneRow($playerId)['is_legend'] ?? 0) !== 0) {
                return self::refuse(3, 'This player is a Legend, so their regalia profile can no longer be changed.');
            }

            return self::asUtf8mb4(function () use ($playerId, $input): array {
                $profile = self::profileRow($playerId);
                $silhouette = $profile['silhouette'] ?? self::DEFAULT_SILHOUETTE;
                $unit = $profile['unit'] ?? self::DEFAULT_UNIT;

                if (array_key_exists('Silhouette', $input)) {
                    $silhouette = $input['Silhouette'];
                    if (!is_string($silhouette) || !isset(RegaliaCatalog::SILHOUETTES[$silhouette])) {
                        return self::invalid('Silhouette', 'Please choose a silhouette.');
                    }
                }
                if (array_key_exists('Unit', $input)) {
                    $unit = $input['Unit'];
                    if (!in_array($unit, self::UNITS, true)) {
                        return self::invalid('Unit', 'Please choose inches or centimetres.');
                    }
                }
                $fields = $input['Fields'] ?? [];
                if (!is_array($fields)) {
                    return self::invalid('Fields', 'Those values could not be read.');
                }

                // Check every value before the first write.
                $catalog = RegaliaCatalog::fields();
                $parsed = [];
                foreach ($fields as $key => $raw) {
                    $key = (string) $key;
                    if (!isset($catalog[$key])) {
                        return self::invalid($key, 'That is not a regalia field.');
                    }
                    $value = self::parse($catalog[$key], $raw, $unit);
                    if (isset($value['Error'])) {
                        return self::invalid($key, $value['Error']);
                    }
                    $parsed[$key] = $value;
                }

                if (array_key_exists('Silhouette', $input) || array_key_exists('Unit', $input)) {
                    self::writeProfile($playerId, $profile, $silhouette, $unit);
                }
                self::writeValues($playerId, $catalog, $parsed);

                return ['Status' => 0];
            });
        });
    }

    /**
     * A player's whole profile. UNFILTERED: it answers for any player and
     * checks nothing, so only the access gate in this class (and tests) may call
     * it. Never forward it from a model, page or endpoint.
     *
     * Values holds only the fields the player has filled in, in catalog order.
     * Value is in the profile's unit for a length, the choice key for a choice
     * and the text as typed otherwise; Cm and Other (the length in the other
     * unit) are set for lengths only. A failed read throws.
     *
     * @return array{Silhouette: string, Unit: string, Values: array<string, array{Value: string, Cm: ?string, Other: ?string, UpdatedAt: string}>}
     */
    public static function load(int $playerId): array
    {
        return self::asUtf8mb4(function () use ($playerId): array {
            $profile = self::profileRow($playerId);
            $unit = $profile['unit'] ?? self::DEFAULT_UNIT;
            $rows = self::valueRows($playerId);

            $values = [];
            foreach (RegaliaCatalog::fields() as $key => $field) {
                if (!isset($rows[$key])) {
                    continue;
                }
                $isLength = $field['kind'] === 'length';
                $stored = $rows[$key][$isLength ? 'length_cm' : 'text_value'];
                if ($stored === null) {
                    continue;
                }
                $values[$key] = [
                    'Value' => $isLength ? RegaliaCatalog::fromCm((string) $stored, $unit) : (string) $stored,
                    'Cm' => $isLength ? (string) $stored : null,
                    'Other' => $isLength ? RegaliaCatalog::fromCm((string) $stored, $unit === 'in' ? 'cm' : 'in') : null,
                    'UpdatedAt' => (string) $rows[$key]['updated_at'],
                ];
            }

            return [
                'Silhouette' => $profile['silhouette'] ?? self::DEFAULT_SILHOUETTE,
                'Unit' => $unit,
                'Values' => $values,
            ];
        });
    }

    /**
     * What $viewer may see of $playerId's profile (spec §6), evaluated against
     * the player's current park and kingdom on every call. The first that
     * applies wins:
     *
     * - a Legend player: 'none' for everyone, the player included;
     * - the player: 'owner', the only level with CanEdit;
     * - an officer over the player (isOfficerFor): 'full';
     * - a regalia coordinator of the player's kingdom or its parent
     *   (isCoordinatorFor): 'full';
     * - a maker the player picked: 'full';
     * - a maker with an open assignment for the player: 'assigned', for the
     *   assigned garments only;
     * - otherwise 'none'.
     *
     * Coordinator, picked-maker and assignment rows count only while the viewer
     * is neither penalty-boxed nor suspended. Garments lists the garments whose
     * fields the viewer may read (every garment for 'owner' and 'full', the
     * union of open assignments for 'assigned'). CanAssign is for
     * officers and coordinators, never over their own profile. A failed read
     * throws; it never grants.
     *
     * @return array{Level: 'owner'|'full'|'assigned'|'none', Via: string, Garments: list<string>, CanEdit: bool, CanAssign: bool}
     */
    public static function access(int $viewer, int $playerId): array
    {
        $none = ['Level' => 'none', 'Via' => '', 'Garments' => [], 'CanEdit' => false, 'CanAssign' => false];
        if ($viewer <= 0 || $playerId <= 0) {
            return $none;
        }
        $player = self::mundaneRow($playerId);
        if ($player === null || (int) $player['is_legend'] !== 0) {
            return $none;
        }
        $all = array_keys(RegaliaCatalog::GARMENTS);
        if ($viewer === $playerId) {
            return ['Level' => 'owner', 'Via' => 'owner', 'Garments' => $all, 'CanEdit' => true, 'CanAssign' => false];
        }
        if (self::officerOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'officer', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        $viewerRow = self::mundaneRow($viewer);
        if (!self::inGoodStanding($viewerRow)) {
            return $none;
        }
        if (self::coordinatorOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'coordinator', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        if (self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_maker WHERE mundane_id = {$playerId} AND maker_id = {$viewer}")) {
            return ['Level' => 'full', 'Via' => 'maker', 'Garments' => $all, 'CanEdit' => false, 'CanAssign' => false];
        }
        // Only an open assignment can grant anything from here. Checking for one
        // first keeps every other viewer (the player profile asks on each view)
        // to reads alone.
        if (!self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment
             WHERE mundane_id = {$playerId} AND maker_id = {$viewer} AND " . self::OPEN . ' LIMIT 1')) {
            return $none;
        }
        // A court hook that failed must not leave access open.
        self::endStaleCourtAssignments("a.mundane_id = {$playerId} AND a.maker_id = {$viewer}");
        $open = array_column(self::rows(
            'SELECT DISTINCT garment FROM ' . DB_PREFIX . "regalia_assignment
             WHERE mundane_id = {$playerId} AND maker_id = {$viewer} AND " . self::OPEN
        ), 'garment');
        $garments = array_values(array_intersect($all, $open));
        if ($garments) {
            return ['Level' => 'assigned', 'Via' => 'assignment', 'Garments' => $garments, 'CanEdit' => false, 'CanAssign' => false];
        }

        return $none;
    }

    /**
     * The profile as $viewer may see it. THE ONLY READ PATH any page or
     * endpoint may use: it asks access() and returns only the permitted
     * fields. VisibleKeys lists every field key the viewer may read, filled in
     * or not. Status 3 when the viewer may see nothing.
     *
     * @return array{Status: int, Error?: string, Access?: array, Player?: array{MundaneId: int, Persona: string, KingdomId: int}, Silhouette?: string, Unit?: string, VisibleKeys?: list<string>, Values?: array<string, array{Value: string, Cm: ?string, Other: ?string, UpdatedAt: string}>}
     */
    public static function view(int $viewer, int $playerId): array
    {
        $access = self::access($viewer, $playerId);
        if ($access['Level'] === 'none') {
            return self::refuse(3, 'You do not have access to this regalia profile.');
        }
        $player = self::mundaneRow($playerId);
        if ($player === null) {
            return self::refuse(3, 'You do not have access to this regalia profile.');
        }
        $profile = self::load($playerId);
        // Full access lists every garment, so this is then every field.
        $visible = RegaliaCatalog::keysFor($access['Garments']);

        return [
            'Status' => 0,
            'Access' => $access,
            'Player' => ['MundaneId' => $playerId, 'Persona' => (string) $player['persona'], 'KingdomId' => (int) $player['kingdom_id']],
            'Silhouette' => $profile['Silhouette'],
            'Unit' => $profile['Unit'],
            'VisibleKeys' => $visible,
            'Values' => array_intersect_key($profile['Values'], array_flip($visible)),
        ];
    }

    /**
     * Should $uid be offered the way into $playerId's regalia page: they may
     * see something there, or may assign a maker. Like access(), which it asks,
     * it can write.
     */
    public static function canOpen(int $uid, int $playerId): bool
    {
        $access = self::access($uid, $playerId);

        return $access['Level'] !== 'none' || $access['CanAssign'];
    }

    /**
     * Does $uid hold EDIT over the player's current park (which HasAuthority
     * walks up to its kingdom, a principality's parent and ORK admins), or over
     * the player's kingdom when the player has no park? Authority only: Legend
     * status is access()'s concern.
     */
    public static function isOfficerFor(int $uid, int $playerId): bool
    {
        if ($uid <= 0 || $playerId <= 0) {
            return false;
        }
        $player = self::mundaneRow($playerId);

        return $player !== null && self::officerOver($uid, $player);
    }

    /**
     * Is $uid, in good standing, a regalia coordinator of the player's current
     * kingdom or of that kingdom's parent, and still a player of the kingdom
     * they coordinate (or of one of its principalities)? A principality's own
     * coordinators cover only the principality.
     */
    public static function isCoordinatorFor(int $uid, int $playerId): bool
    {
        if ($uid <= 0 || $playerId <= 0) {
            return false;
        }
        $player = self::mundaneRow($playerId);

        return $player !== null && self::inGoodStanding(self::mundaneRow($uid)) && self::coordinatorOver($uid, $player);
    }

    /**
     * Let $makerId read the owner's whole profile. Only the owner calls this.
     * Status 1 for themself, a Legend or an unknown player; adding a maker
     * already picked changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function addMaker(int $uid, int $makerId): array
    {
        $owner = $uid > 0 ? self::mundaneRow($uid) : null;
        if ($owner === null || (int) $owner['is_legend'] !== 0) {
            return self::refuse(3, 'Only the player can choose their regalia makers.');
        }
        if ($makerId === $uid) {
            return self::refuse(1, 'You can already see your own profile.');
        }
        $maker = $makerId > 0 ? self::mundaneRow($makerId) : null;
        if ($maker === null || (int) $maker['is_legend'] !== 0) {
            return self::refuse(1, 'That player cannot be added as a maker.');
        }
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_maker (mundane_id, maker_id, created_at)
             VALUES ({$uid}, {$makerId}, NOW())
             ON DUPLICATE KEY UPDATE maker_id = maker_id"
        );

        return ['Status' => 0];
    }

    /**
     * Take a maker off the owner's list. Removing one not on it changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function removeMaker(int $uid, int $makerId): array
    {
        if ($uid <= 0) {
            return self::refuse(3, 'Only the player can choose their regalia makers.');
        }
        self::write('DELETE FROM ' . DB_PREFIX . "regalia_maker WHERE mundane_id = {$uid} AND maker_id = " . $makerId);

        return ['Status' => 0];
    }

    /**
     * The makers $uid picked. Callers pass the session's own uid.
     *
     * @return list<array{MundaneId: int, Persona: string}>
     */
    public static function makers(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }

        return self::people(
            'SELECT m.mundane_id, m.persona FROM ' . DB_PREFIX . 'regalia_maker r
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = r.maker_id
             WHERE r.mundane_id = {$uid} ORDER BY m.persona, m.mundane_id"
        );
    }

    /** May $uid appoint and remove this kingdom's regalia coordinators? */
    public static function canManageCoordinators(int $uid, int $kingdomId): bool
    {
        return $uid > 0 && $kingdomId > 0
            && (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT);
    }

    /**
     * Appoint a regalia coordinator for $kingdomId. The appointee must be a
     * player of that kingdom or of one of its principalities, and not a Legend
     * (Status 1). Appointing one already appointed changes nothing. On success
     * Active and Inactive say whether the row grants anything today, as
     * coordinators() does; both are left out when that cannot be read, since
     * the appointment was made all the same.
     *
     * @return array{Status: int, Error?: string, Active?: bool, Inactive?: ''|'legend'|'moved'|'standing'}
     */
    public static function addCoordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        if (!self::canManageCoordinators($uid, $kingdomId)) {
            return self::refuse(3, "Only the kingdom's officers can appoint regalia coordinators.");
        }
        $appointee = $mundaneId > 0 ? self::mundaneRow($mundaneId) : null;
        if ($appointee === null || (int) $appointee['is_legend'] !== 0) {
            return self::refuse(1, 'That player cannot be appointed.');
        }
        $home = (int) $appointee['kingdom_id'];
        $inKingdom = $home === $kingdomId || ($home > 0 && self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . "kingdom WHERE kingdom_id = {$home} AND parent_kingdom_id = {$kingdomId}"
        ));
        if (!$inKingdom) {
            return self::refuse(1, 'A regalia coordinator must be a player of this kingdom or one of its principalities.');
        }
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_coordinator (kingdom_id, mundane_id, appointed_by, created_at)
             VALUES ({$kingdomId}, {$mundaneId}, {$uid}, NOW())
             ON DUPLICATE KEY UPDATE mundane_id = mundane_id"
        );
        try {
            $row = self::coordinatorRows($kingdomId, $mundaneId)[0] ?? [];
        } catch (Throwable $e) {
            // The appointment stands; only its standing is unknown.
            error_log('Regalia: coordinator standing unreadable for kingdom ' . $kingdomId . ' (' . get_class($e) . ')');
            $row = [];
        }

        return ['Status' => 0] + array_intersect_key($row, ['Active' => 0, 'Inactive' => 0]);
    }

    /**
     * Remove a regalia coordinator. Removing one not appointed changes nothing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function removeCoordinator(int $uid, int $kingdomId, int $mundaneId): array
    {
        if (!self::canManageCoordinators($uid, $kingdomId)) {
            return self::refuse(3, "Only the kingdom's officers can remove regalia coordinators.");
        }
        self::write('DELETE FROM ' . DB_PREFIX . "regalia_coordinator WHERE kingdom_id = {$kingdomId} AND mundane_id = " . $mundaneId);

        return ['Status' => 0];
    }

    /**
     * A kingdom's own regalia coordinators (not its principalities'), for the
     * kingdom page's coordinator panel. Null unless $uid canManageCoordinators()
     * for the kingdom: the personas and standings are for nobody else.
     *
     * Active is false when the row grants nothing today, as access() decides:
     * Inactive 'legend' for a coordinator who is now a Legend (this never
     * changes back), 'moved' for one no longer a player of the kingdom or one
     * of its principalities, 'standing' for one suspended or penalty-boxed.
     * The row is kept and, but for a Legend, grants again once that changes.
     *
     * @return list<array{MundaneId: int, Persona: string, Active: bool, Inactive: ''|'legend'|'moved'|'standing'}>|null
     */
    public static function coordinators(int $uid, int $kingdomId): ?array
    {
        if (!self::canManageCoordinators($uid, $kingdomId)) {
            return null;
        }

        return self::coordinatorRows($kingdomId);
    }

    /**
     * coordinators() without its permission check; $mundaneId, when given,
     * narrows to that one row.
     *
     * @return list<array{MundaneId: int, Persona: string, Active: bool, Inactive: ''|'legend'|'moved'|'standing'}>
     */
    private static function coordinatorRows(int $kingdomId, int $mundaneId = 0): array
    {
        $only = $mundaneId > 0 ? " AND c.mundane_id = {$mundaneId}" : '';
        $rows = self::rows(
            'SELECT m.mundane_id, m.persona, m.penalty_box, m.suspended, m.is_legend,
                    (m.kingdom_id = c.kingdom_id OR mk.parent_kingdom_id = c.kingdom_id) AS in_kingdom
             FROM ' . DB_PREFIX . 'regalia_coordinator c
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = c.mundane_id
             LEFT JOIN ' . DB_PREFIX . "kingdom mk ON mk.kingdom_id = m.kingdom_id
             WHERE c.kingdom_id = {$kingdomId}{$only} ORDER BY m.persona, m.mundane_id"
        );

        return array_map(static function (array $row): array {
            $inactive = match (true) {
                (int) $row['is_legend'] !== 0 => 'legend',
                (int) $row['in_kingdom'] !== 1 => 'moved',
                !self::inGoodStanding($row) => 'standing',
                default => '',
            };

            return [
                'MundaneId' => (int) $row['mundane_id'],
                'Persona' => (string) $row['persona'],
                'Active' => $inactive === '',
                'Inactive' => $inactive,
            ];
        }, $rows);
    }

    /**
     * Assign $makerId to make one garment for $playerId (spec §7). Only an
     * officer or coordinator over the recipient (access() CanAssign) may, so
     * never the recipient. Status 1 for an unknown garment; the recipient, the
     * person assigning, a Legend, an unknown player or one suspended or
     * penalty-boxed as the maker; or a non-zero $courtAwardId that is not a court
     * line for this recipient.
     *
     * Assignments are kept per source (ruling R4): an open assignment for the
     * same player, maker, garment and court award (0 for none) is returned as it
     * is, not extended, while another source for the same piece gets its own
     * row, so ending one court line never takes away access another line or a
     * manual assignment gave. A new row expires six months from now. The maker,
     * and only the maker, is notified, unless they already had open access to
     * that piece through another source.
     *
     * @return array{Status: int, Error?: string, AssignmentId?: int}
     */
    public static function assign(int $uid, int $playerId, int $makerId, string $garment, int $courtAwardId = 0): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can assign a maker.');
        }
        if (!isset(RegaliaCatalog::GARMENTS[$garment])) {
            return self::refuse(1, 'Please choose a garment.');
        }
        $why = self::makerRefusal($uid, $playerId, $makerId);
        if ($why !== null) {
            return self::refuse(1, $why);
        }
        $courtAwardId = max(0, $courtAwardId);
        if ($courtAwardId > 0 && (self::courtLine($courtAwardId)['mundane_id'] ?? 0) !== $playerId) {
            return self::refuse(1, 'That court award is not for this player.');
        }

        $notify = false;
        $result = self::transaction($playerId, function () use ($uid, $playerId, $makerId, $garment, $courtAwardId, &$notify): array {
            [$id, $notify] = self::insertAssignment($uid, $playerId, $makerId, $garment, $courtAwardId);

            return ['Status' => 0, 'AssignmentId' => $id];
        });

        if ($notify && $result['Status'] === 0) {
            self::notifyAssigned($playerId, $makerId, $garment);
        }

        return $result;
    }

    /** Why $makerId cannot be assigned by $uid to make for $playerId, or null if they can. */
    private static function makerRefusal(int $uid, int $playerId, int $makerId): ?string
    {
        if ($makerId === $uid) {
            return 'You cannot assign yourself as the maker. Ask another officer or regalia coordinator to record it.';
        }
        $maker = $makerId > 0 && $makerId !== $playerId ? self::mundaneRow($makerId) : null;
        if ($maker === null || (int) $maker['is_legend'] !== 0 || !self::inGoodStanding($maker)) {
            return 'That player cannot be assigned as the maker.';
        }

        return null;
    }

    /**
     * The writes of assign(), once it has checked who may assign what: the
     * open assignment for this source, or a new one. Opens no transaction (the
     * caller holds the recipient's row); throws on failure.
     *
     * @return array{int, bool} the assignment id, and whether the maker should
     *     be told (a new row, and no open access to the piece from elsewhere)
     */
    private static function insertAssignment(int $uid, int $playerId, int $makerId, string $garment, int $courtAwardId): array
    {
        $quoted = self::quote($garment);
        $piece = "mundane_id = {$playerId} AND maker_id = {$makerId} AND garment = {$quoted} AND " . self::OPEN;
        $openId = static fn (): int => (int) (self::rows(
            'SELECT MAX(assignment_id) AS id FROM ' . DB_PREFIX . "regalia_assignment
             WHERE {$piece} AND court_award_id = {$courtAwardId}"
        )[0]['id'] ?? 0);

        $id = $openId();
        if ($id > 0) {
            return [$id, false];
        }
        $notify = !self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment WHERE {$piece} LIMIT 1");
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_assignment
             (mundane_id, maker_id, garment, court_award_id, created_by, created_at, expires_at)
             VALUES ({$playerId}, {$makerId}, {$quoted}, {$courtAwardId}, {$uid}, NOW(), NOW() + INTERVAL 6 MONTH)"
        );
        // Read back by value: lastInsertId() is not trusted here.
        $id = $openId();
        if ($id <= 0) {
            throw new RuntimeException('assignment not stored');
        }

        return [$id, $notify];
    }

    /** Tell the maker, and only the maker, of a new assignment. */
    private static function notifyAssigned(int $playerId, int $makerId, string $garment): void
    {
        $persona = (string) (self::mundaneRow($playerId)['persona'] ?? '');
        Ork3::$Lib->notification->Add(
            $makerId,
            'regalia_assigned',
            'You have been assigned to make a ' . RegaliaCatalog::GARMENTS[$garment] . ' for ' . $persona . '.',
            (defined('UIR') ? UIR : '') . 'Regalia/work'
        );
    }

    /**
     * Give a not-ended assignment, expired or not, six more months from now.
     * Only an officer or coordinator over the recipient; the maker cannot.
     * Status 1 when another open assignment has the same player, maker, garment
     * and court award (ruling R5), so two rows never grant the same thing.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function renew(int $uid, int $assignmentId): array
    {
        $row = self::managedAssignment($uid, $assignmentId);
        if ($row === null) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can renew this.');
        }
        if ($row['ended_at'] !== null) {
            return self::refuse(1, 'That assignment has already ended.');
        }
        if (self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . 'regalia_assignment
             WHERE mundane_id = ' . (int) $row['mundane_id'] . ' AND maker_id = ' . (int) $row['maker_id'] . '
               AND garment = ' . self::quote((string) $row['garment']) . ' AND court_award_id = ' . (int) $row['court_award_id'] . "
               AND assignment_id <> {$assignmentId} AND " . self::OPEN . ' LIMIT 1'
        )) {
            return self::refuse(1, 'This maker already has an open assignment for that piece.');
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment SET expires_at = NOW() + INTERVAL 6 MONTH
             WHERE assignment_id = {$assignmentId} AND ended_at IS NULL"
        );

        return ['Status' => 0];
    }

    /**
     * End a not-ended assignment, expired or not, as 'removed'. Only an officer
     * or coordinator over the recipient.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function remove(int $uid, int $assignmentId): array
    {
        $row = self::managedAssignment($uid, $assignmentId);
        if ($row === null) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can remove this.');
        }

        return self::endAssignment($row, $uid, 'removed');
    }

    /**
     * The maker says the piece is finished. Only the assigned maker may. The
     * piece is one thing however many sources granted it (ruling R4), so every
     * not-ended assignment, expired ones included, for the same player, maker
     * and garment ends as 'done', not only this one. Each court award among
     * them with no other not-ended assignment left has its regalia tracking
     * become Complete, unless it is already finished; row_version moves with it,
     * so a planner still showing the old status cannot save over it. An expired
     * row of another garment still counts as remaining, since an officer may
     * renew it.
     *
     * @return array{Status: int, Error?: string}
     */
    public static function markDone(int $uid, int $assignmentId): array
    {
        $row = $uid > 0 && $assignmentId > 0 ? self::assignmentRow($assignmentId) : null;
        if ($row === null || (int) $row['maker_id'] !== $uid) {
            return self::refuse(3, 'Only the assigned maker can mark this done.');
        }
        if ($row['ended_at'] !== null) {
            return self::refuse(1, 'That assignment has already ended.');
        }
        $playerId = (int) $row['mundane_id'];
        $piece = "mundane_id = {$playerId} AND maker_id = {$uid} AND garment = " . self::quote((string) $row['garment']) . ' AND ended_at IS NULL';

        return self::transaction($playerId, static function () use ($uid, $piece): array {
            $lines = array_map('intval', array_column(self::rows(
                'SELECT DISTINCT court_award_id FROM ' . DB_PREFIX . "regalia_assignment WHERE {$piece} AND court_award_id > 0"
            ), 'court_award_id'));
            self::write(
                'UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$uid}, end_reason = 'done' WHERE {$piece}"
            );
            foreach ($lines as $courtAwardId) {
                if (!self::rows(
                    'SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment
                     WHERE court_award_id = {$courtAwardId} AND ended_at IS NULL LIMIT 1"
                )) {
                    self::write('UPDATE ' . DB_PREFIX . "court_award SET regalia_status = " . Court::REGALIA_COMPLETE . ", row_version = row_version + 1
                         WHERE court_award_id = {$courtAwardId} AND regalia_status NOT IN (" . self::FINISHED . ')');
                }
            }

            return ['Status' => 0];
        });
    }

    /**
     * A court line's regalia state: its regalia maker (0 for none), its
     * recipient (0 when the line does not exist) and the garments ticked on it,
     * in catalog order.
     *
     * @return array{MakerId: int, RecipientId: int, Garments: list<string>}
     */
    public static function courtState(int $courtAwardId): array
    {
        $line = $courtAwardId > 0 ? self::courtLine($courtAwardId) : null;

        return [
            'MakerId' => (int) ($line['regalia_maker_id'] ?? 0),
            'RecipientId' => (int) ($line['mundane_id'] ?? 0),
            'Garments' => $courtAwardId > 0 ? (self::courtPieces([$courtAwardId])[$courtAwardId] ?? []) : [],
        ];
    }

    /**
     * One Court Planner save of a line that sends its regalia maker or pieces
     * (spec §7), all in one transaction: $writeFields (the line's field write,
     * true when it wrote the row) and then the regalia half, applyCourtSave().
     * The recipient's row and the line's row are locked first, as assign()
     * locks the recipient, so no other save can change the maker between this
     * save's write and its grants, and the grants are only ever for the maker
     * and recipient this save wrote.
     *
     * Null, with nothing written, when the line is gone or $writeFields wrote
     * nothing (a stale row_version). Otherwise as applyCourtSave(). Throws, with
     * nothing written, when any of it fails (the regalia tables unreadable, a
     * lost lock): the caller may then save its other fields without the maker.
     *
     * @param list<string>|null $garments the ticked pieces; null when not sent
     * @param callable(): bool $writeFields
     * @return array{Access: 'granted'|'unchanged'|'refused'|'partial'|'done', Error?: string, Granted?: list<string>}|null
     */
    public static function saveCourtLine(int $uid, int $courtAwardId, ?array $garments, callable $writeFields): ?array
    {
        global $DB;
        $notify = [];
        $DB->BeginTrans();
        try {
            $before = self::lockCourtLine($courtAwardId);
            if ($before === null || !$writeFields()) {
                $DB->RollbackTrans();

                return null;
            }
            $result = self::applyCourtSave($uid, $courtAwardId, $before, $garments, $notify);
            if (!$DB->CommitTrans()) {
                throw new RuntimeException('commit failed');
            }
        } catch (Throwable $e) {
            $DB->RollbackTrans();
            throw $e;
        }
        // Committed: a notice that fails must not read as a failed save.
        foreach ($notify as [$playerId, $makerId, $garment]) {
            try {
                self::notifyAssigned($playerId, $makerId, $garment);
            } catch (Throwable $e) {
                error_log('Regalia: assignment notice failed for line ' . $courtAwardId . ' (' . get_class($e) . ')');
            }
        }

        return $result;
    }

    /**
     * Lock a court line for saveCourtLine(): its recipient's row, then its own.
     * Null when the line does not exist. Throws when it, or its stored pieces,
     * cannot be read, or its recipient changed while it was being locked.
     *
     * @return array{MakerId: int, RecipientId: int, Garments: list<string>}|null
     */
    private static function lockCourtLine(int $courtAwardId): ?array
    {
        $recipient = (int) (self::courtLine($courtAwardId)['mundane_id'] ?? 0);
        if ($recipient <= 0) {
            return null;
        }
        self::rows('SELECT 1 FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $recipient . ' FOR UPDATE');
        $line = self::rows(
            'SELECT mundane_id, IFNULL(regalia_maker_id, 0) AS regalia_maker_id FROM '
            . DB_PREFIX . 'court_award WHERE court_award_id = ' . $courtAwardId . ' FOR UPDATE'
        )[0] ?? null;
        if ($line === null) {
            return null;
        }
        if ((int) $line['mundane_id'] !== $recipient) {
            throw new RuntimeException('court line recipient changed');
        }

        return [
            'MakerId' => (int) $line['regalia_maker_id'],
            'RecipientId' => $recipient,
            'Garments' => self::courtPieces([$courtAwardId])[$courtAwardId] ?? [],
        ];
    }

    /**
     * The garments ticked on each of these court lines, in catalog order. Lines
     * with none are left out.
     *
     * @param list<int> $courtAwardIds
     * @return array<int, list<string>>
     */
    public static function courtPieces(array $courtAwardIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $courtAwardIds), static fn (int $id): bool => $id > 0)));
        if (!$ids) {
            return [];
        }
        $order = array_flip(array_keys(RegaliaCatalog::GARMENTS));
        $pieces = [];
        foreach (self::rows(
            'SELECT court_award_id, garment FROM ' . DB_PREFIX . 'regalia_court_piece WHERE court_award_id IN (' . implode(',', $ids) . ')'
        ) as $row) {
            if (isset($order[$row['garment']])) {
                $pieces[(int) $row['court_award_id']][] = (string) $row['garment'];
            }
        }
        foreach ($pieces as &$garments) {
            usort($garments, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
        }

        return $pieces;
    }

    /**
     * Measurement access for the pieces ticked on these court lines, as the
     * Court Planner shows it to $viewer beside the pieces: per line, per ticked
     * piece in catalog order, 'open' (this line gives its current maker access
     * now), 'expired' (it did, the assignment is past its date and an officer
     * may renew it), 'ended' (it did, and that access has ended) or 'none' (this
     * line never gave this maker access to it, as when the grant was refused).
     *
     * Only the line's own assignments to its current maker count, so nothing
     * about other sources shows; a line the court has cancelled or finished
     * reads as ended even before its rows are. Lines without a maker or pieces
     * are left out, and so is every line whose recipient $viewer may not assign
     * makers for (access() CanAssign): the recipient never learns of
     * assignments, and a court editor without authority over the recipient
     * sees nothing of them. Reads only.
     *
     * @param list<int> $courtAwardIds
     * @return array<int, array<string, 'open'|'expired'|'ended'|'none'>>
     */
    public static function courtPieceAccess(int $viewer, array $courtAwardIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $courtAwardIds), static fn (int $id): bool => $id > 0)));
        if ($viewer <= 0 || !$ids) {
            return [];
        }
        $p = DB_PREFIX;
        $rows = self::rows(
            "SELECT ca.court_award_id, ca.mundane_id, p.garment,
                    (ca.status = 'cancelled' OR ca.regalia_status IN (" . self::FINISHED . ")) AS is_closed,
                    MAX(a.assignment_id IS NOT NULL) AS was_granted,
                    MAX(a.assignment_id IS NOT NULL AND a.ended_at IS NULL AND a.expires_at > NOW()) AS is_open,
                    MAX(a.assignment_id IS NOT NULL AND a.ended_at IS NULL) AS is_live
             FROM {$p}court_award ca
             JOIN {$p}regalia_court_piece p ON p.court_award_id = ca.court_award_id
             LEFT JOIN {$p}regalia_assignment a
               ON a.court_award_id = ca.court_award_id AND a.maker_id = ca.regalia_maker_id AND a.garment = p.garment
             WHERE ca.court_award_id IN (" . implode(',', $ids) . ")
               AND ca.regalia_maker_id > 0 AND ca.mundane_id <> {$viewer}
             GROUP BY ca.court_award_id, ca.mundane_id, p.garment, ca.status, ca.regalia_status"
        );
        $found = [];
        $mayAssign = [];
        foreach ($rows as $row) {
            $recipient = (int) $row['mundane_id'];
            $mayAssign[$recipient] ??= self::canAssign($viewer, $recipient);
            if (!$mayAssign[$recipient]) {
                continue;
            }
            $state = match (true) {
                (int) $row['was_granted'] !== 1 => 'none',
                (int) $row['is_closed'] === 1 => 'ended',
                (int) $row['is_open'] === 1 => 'open',
                (int) $row['is_live'] === 1 => 'expired',
                default => 'ended',
            };
            $found[(int) $row['court_award_id']][(string) $row['garment']] = $state;
        }
        $out = [];
        foreach ($found as $id => $states) {
            foreach (array_keys(RegaliaCatalog::GARMENTS) as $garment) {
                if (isset($states[$garment])) {
                    $out[$id][$garment] = $states[$garment];
                }
            }
        }

        return $out;
    }

    /**
     * The regalia half of saveCourtLine(), inside its transaction, after the
     * field write: $before is the line as lockCourtLine() read it before that
     * write. $garments is the ticked set as sent (unknown keys are dropped);
     * null means the client did not send it, so the stored pieces stand.
     * Opens no transaction; throws on failure.
     *
     * The pieces are stored with the line whoever saves. Open assignments from
     * this line whose maker or garment no longer matches end. New assignments
     * are made only for what the save changed: every ticked piece when the maker
     * changed, else only pieces newly ticked. So a save that changes neither
     * (a notes edit) never recreates or extends access that expired, was marked
     * done or was removed. When something would be created, Access says:
     * 'refused' when nothing was granted because $uid is not an officer or
     * coordinator over the recipient (or the maker cannot be assigned, or no
     * piece could be stored; Error says why), 'partial' when some pieces were
     * granted before one failed (Error names both), 'done' when the line's
     * regalia tracking is Complete or Not Needed, else 'granted'. Granted lists
     * the pieces given (for 'granted' and 'partial'). Each new grant whose maker must hear of it
     * is added to $notify, to send once the transaction commits.
     *
     * @param array{MakerId: int, RecipientId: int, Garments: list<string>} $before
     * @param list<string>|null $garments
     * @param list<array{int, int, string}> $notify recipient, maker, garment
     * @return array{Access: 'granted'|'unchanged'|'refused'|'partial'|'done', Error?: string, Granted?: list<string>}
     */
    private static function applyCourtSave(int $uid, int $courtAwardId, array $before, ?array $garments, array &$notify): array
    {
        // Read under the lock this save holds, so it is the maker it wrote.
        $line = self::courtLine($courtAwardId);
        if ($line === null || $line['mundane_id'] !== $before['RecipientId']) {
            throw new RuntimeException('court line changed under its lock');
        }
        $makerId = (int) $line['regalia_maker_id'];
        $recipient = $before['RecipientId'];
        $stored = $before['Garments'];
        $wanted = $garments === null ? $stored : self::garmentKeys($garments);

        if ($wanted !== $stored) {
            self::write('DELETE FROM ' . DB_PREFIX . "regalia_court_piece WHERE court_award_id = {$courtAwardId}");
            foreach ($wanted as $garment) {
                self::write(
                    'INSERT INTO ' . DB_PREFIX . 'regalia_court_piece (court_award_id, garment) VALUES ('
                    . $courtAwardId . ', ' . self::quote($garment) . ')'
                );
            }
        }
        $kept = $wanted ? 'a.garment NOT IN (' . implode(', ', array_map(static fn (string $g): string => self::quote($g), $wanted)) . ')' : '1 = 1';
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment a
             SET a.end_reason = IF(a.maker_id <> {$makerId}, 'maker_changed', 'unticked'),
                 a.ended_at = NOW(), a.ended_by = {$uid}
             WHERE a.court_award_id = {$courtAwardId} AND a.ended_at IS NULL
               AND (a.maker_id <> {$makerId} OR {$kept})"
        );
        self::syncCourtAward($courtAwardId);

        $create = $makerId <= 0 ? [] : ($makerId !== $before['MakerId'] ? $wanted : array_values(array_diff($wanted, $stored)));
        if (!$create || $line['status'] === 'cancelled') {
            return ['Access' => 'unchanged'];
        }
        if (in_array((int) $line['regalia_status'], [Court::REGALIA_COMPLETE, Court::REGALIA_NOT_NEEDED], true)) {
            return ['Access' => 'done'];
        }
        if (!self::access($uid, $recipient)['CanAssign']) {
            return [
                'Access' => 'refused',
                'Error' => 'Maker credited, but no measurement access was given: only an officer or regalia coordinator over this player can grant it.',
            ];
        }
        $why = self::makerRefusal($uid, $recipient, $makerId);
        if ($why !== null) {
            return ['Access' => 'refused', 'Error' => 'Maker credited, but no measurement access was given: ' . $why];
        }
        $granted = [];
        foreach ($create as $garment) {
            // A piece that cannot be stored undoes only itself. If the savepoint
            // is gone too (the transaction was lost), the whole save fails.
            self::write('SAVEPOINT regalia_court_piece');
            try {
                [, $isNew] = self::insertAssignment($uid, $recipient, $makerId, $garment, $courtAwardId);
            } catch (Throwable $e) {
                self::write('ROLLBACK TO SAVEPOINT regalia_court_piece');
                error_log('Regalia: court grant failed for line ' . $courtAwardId . ' (' . get_class($e) . ')');
                $failed = 'That could not be saved, so nothing was changed. Please try again.';
                if (!$granted) {
                    return ['Access' => 'refused', 'Error' => 'Maker credited, but no measurement access was given: ' . $failed];
                }
                $label = static fn (array $keys): string => implode(', ', array_map(static fn (string $g): string => explode(' / ', RegaliaCatalog::GARMENTS[$g])[0], $keys));

                return [
                    'Access' => 'partial',
                    'Error' => 'Measurement access was given for ' . $label($granted) . ', but not for '
                        . $label(array_values(array_diff($create, $granted))) . ': ' . $failed,
                    'Granted' => $granted,
                ];
            }
            if ($isNew) {
                $notify[] = [$recipient, $makerId, $garment];
            }
            $granted[] = $garment;
        }

        return ['Access' => 'granted', 'Granted' => $granted];
    }

    /**
     * End this court line's open assignments when the line is gone
     * ('court_removed'), cancelled ('court_cancelled'), its regalia tracking is
     * Complete ('done') or Not Needed ('not_needed'), or its maker differs
     * ('maker_changed'). Never reopens anything. A line that no longer exists also loses its stored pieces; the
     * ended assignment rows are kept.
     */
    public static function syncCourtAward(int $courtAwardId): void
    {
        self::syncCourtAwards([$courtAwardId]);
    }

    /**
     * Forget the pieces ticked on a court line, as when a cancelled line is
     * revived as new. Its assignments are left as they are.
     */
    public static function forgetCourtPieces(int $courtAwardId): void
    {
        if ($courtAwardId > 0) {
            self::write('DELETE FROM ' . DB_PREFIX . "regalia_court_piece WHERE court_award_id = {$courtAwardId}");
        }
    }

    /**
     * syncCourtAward() for several lines in one statement.
     *
     * @param list<int> $courtAwardIds
     */
    public static function syncCourtAwards(array $courtAwardIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $courtAwardIds), static fn (int $id): bool => $id > 0)));
        if (!$ids) {
            return;
        }
        $in = implode(',', $ids);
        self::endStaleCourtAssignments("a.court_award_id IN ({$in})");
        self::write(
            'DELETE p FROM ' . DB_PREFIX . 'regalia_court_piece p
             LEFT JOIN ' . DB_PREFIX . "court_award ca ON ca.court_award_id = p.court_award_id
             WHERE p.court_award_id IN ({$in}) AND ca.court_award_id IS NULL"
        );
    }

    /**
     * The garment to pre-tick for an award, from whole words of its name
     * (case-insensitive): knights, squires, men-at-arms and pages a belt;
     * paragons and masters a sash; a title naming a crown or coronet the head.
     * Otherwise none, so "Guildmaster" or "Knighthood" suggests nothing.
     *
     * @return list<string>
     */
    public static function suggestGarments(string $awardName, bool $isTitle = true): array
    {
        $name = mb_strtolower($awardName, 'UTF-8');
        $word = static fn (string $words): bool => (bool) preg_match('/(?<![\p{L}\p{N}])(?:' . $words . ')s?(?![\p{L}\p{N}])/u', $name);
        if ($word('knight|squire|man-at-arms|men-at-arms|page')) {
            return ['belt'];
        }
        if ($word('paragon|master')) {
            return ['sash'];
        }
        if ($isTitle && $word('crown|coronet')) {
            return ['head'];
        }

        return [];
    }

    /**
     * The player's not-ended assignments, expired ones included and flagged,
     * for an officer or coordinator over the player. Empty for anyone else,
     * the player above all: the recipient never sees their assignments.
     *
     * @return list<array{AssignmentId: int, MakerId: int, MakerPersona: string, Garment: string, ExpiresAt: string, Expired: bool}>
     */
    public static function listForPlayer(int $uid, int $playerId): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return [];
        }
        self::endStaleCourtAssignments("a.mundane_id = {$playerId}");
        $rows = self::rows(
            'SELECT a.assignment_id, a.maker_id, m.persona, a.garment, a.expires_at, a.expires_at <= NOW() AS expired
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.maker_id
             WHERE a.mundane_id = {$playerId} AND a.ended_at IS NULL AND m.is_legend = 0
             ORDER BY a.expires_at, a.assignment_id"
        );

        return array_map(static fn (array $row): array => [
            'AssignmentId' => (int) $row['assignment_id'],
            'MakerId' => (int) $row['maker_id'],
            'MakerPersona' => (string) $row['persona'],
            'Garment' => (string) $row['garment'],
            'ExpiresAt' => (string) $row['expires_at'],
            'Expired' => (int) $row['expired'] === 1,
        ], $rows);
    }

    /**
     * A maker's work list: open assignments and the players who picked them,
     * Legends left out. Empty for a penalty-boxed or suspended maker.
     *
     * @return array{Assigned: list<array{AssignmentId: int, MundaneId: int, Persona: string, Garment: string, ExpiresAt: string}>, PickedBy: list<array{MundaneId: int, Persona: string}>}
     */
    public static function workFor(int $uid): array
    {
        $empty = ['Assigned' => [], 'PickedBy' => []];
        $me = $uid > 0 ? self::mundaneRow($uid) : null;
        if (!self::inGoodStanding($me) || (int) $me['is_legend'] !== 0) {
            return $empty;
        }
        self::endStaleCourtAssignments("a.maker_id = {$uid}");
        $rows = self::rows(
            'SELECT a.assignment_id, a.mundane_id, m.persona, a.garment, a.expires_at
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.mundane_id
             WHERE a.maker_id = {$uid} AND a.ended_at IS NULL AND a.expires_at > NOW() AND m.is_legend = 0
             ORDER BY m.persona, a.assignment_id"
        );

        return [
            'Assigned' => array_map(static fn (array $row): array => [
                'AssignmentId' => (int) $row['assignment_id'],
                'MundaneId' => (int) $row['mundane_id'],
                'Persona' => (string) $row['persona'],
                'Garment' => (string) $row['garment'],
                'ExpiresAt' => (string) $row['expires_at'],
            ], $rows),
            'PickedBy' => self::people(
                'SELECT m.mundane_id, m.persona FROM ' . DB_PREFIX . 'regalia_maker r
                 JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = r.mundane_id
                 WHERE r.maker_id = {$uid} AND m.is_legend = 0 ORDER BY m.persona, m.mundane_id"
            ),
        ];
    }

    /**
     * Move $from's regalia data to $to, for a player merge. The survivor keeps
     * their own profile row and values and gains the ones they lack; picks (both
     * ways), coordinator rows, assignments and court regalia credits are
     * re-pointed. Nothing is duplicated and nobody ends up their own maker:
     * assignments that would be, and all but the longest-running of two open
     * rows for the same piece and source, end as 'merged' (ended_by 0).
     *
     * False means the merge must stop. On its own this is all or nothing.
     * Inside a caller's transaction (Player::MergePlayer's) it opens none: the
     * caller holds the survivor's row and must roll back on false.
     */
    public static function mergePlayers(int $from, int $to): bool
    {
        global $DB;
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return false;
        }
        if (!$DB->InTrans()) {
            return self::transaction($to, static function () use ($from, $to): array {
                self::moveRows($from, $to);

                return ['Status' => 0];
            })['Status'] === 0;
        }
        try {
            self::moveRows($from, $to);
        } catch (Throwable $e) {
            error_log('Regalia: merge move failed for player ' . $to . ' (' . get_class($e) . ')');
            return false;
        }

        return true;
    }

    /**
     * The writes of mergePlayers(). Opens no transaction; throws on failure.
     */
    private static function moveRows(int $from, int $to): void
    {
        $p = DB_PREFIX;
        // IGNORE leaves behind each row whose key the survivor already holds;
        // the delete that follows drops it.
        foreach ([
            ['regalia_profile', 'mundane_id'],
            ['regalia_value', 'mundane_id'],
            ['regalia_maker', 'mundane_id'],
            ['regalia_maker', 'maker_id'],
            ['regalia_coordinator', 'mundane_id'],
        ] as [$table, $column]) {
            self::write("UPDATE IGNORE {$p}{$table} SET {$column} = {$to} WHERE {$column} = {$from}");
            self::write("DELETE FROM {$p}{$table} WHERE {$column} = {$from}");
        }
        self::write("DELETE FROM {$p}regalia_maker WHERE mundane_id = {$to} AND maker_id = {$to}");
        self::write("UPDATE {$p}regalia_coordinator SET appointed_by = {$to} WHERE appointed_by = {$from}");

        // The court credit moves with its assignments, or the court backstop
        // would end them as 'maker_changed'.
        self::write("UPDATE {$p}court_award SET regalia_maker_id = {$to}, row_version = row_version + 1 WHERE regalia_maker_id = {$from}");
        // Nobody is their own regalia maker: a line for either player that now
        // credits the survivor loses the credit (its assignments end below), and
        // with no maker an Assigned line is Pending again (the court's maker rule).
        self::write(
            "UPDATE {$p}court_award
             SET regalia_maker_id = NULL,
                 regalia_status = IF(regalia_status = " . Court::REGALIA_ASSIGNED . ', ' . Court::REGALIA_PENDING . ", regalia_status),
                 row_version = row_version + 1
             WHERE regalia_maker_id = {$to} AND mundane_id IN ({$from}, {$to})"
        );
        foreach (['mundane_id', 'maker_id', 'created_by', 'ended_by'] as $column) {
            self::write("UPDATE {$p}regalia_assignment SET {$column} = {$to} WHERE {$column} = {$from}");
        }
        $end = "a.ended_at = NOW(), a.ended_by = 0, a.end_reason = 'merged'";
        self::write(
            "UPDATE {$p}regalia_assignment a SET {$end}
             WHERE a.mundane_id = {$to} AND a.maker_id = {$to} AND a.ended_at IS NULL"
        );
        self::write(
            "UPDATE {$p}regalia_assignment a
             JOIN {$p}regalia_assignment b
               ON b.mundane_id = a.mundane_id AND b.maker_id = a.maker_id
              AND b.garment = a.garment AND b.court_award_id = a.court_award_id
              AND (b.expires_at > a.expires_at OR (b.expires_at = a.expires_at AND b.assignment_id > a.assignment_id))
              AND b.ended_at IS NULL AND b.expires_at > NOW()
             SET {$end}
             WHERE (a.mundane_id = {$to} OR a.maker_id = {$to}) AND a.ended_at IS NULL AND a.expires_at > NOW()"
        );
    }

    /**
     * End, as 'legend', every not-ended assignment, expired ones included, that
     * a new Legend receives or is making; $uid converted them. For
     * Legend::convert, inside its transaction: it opens none of its own and
     * throws on failure, so the conversion rolls back. Nothing reopens them.
     */
    public static function endAllForLegend(int $mundaneId, int $uid): void
    {
        if ($mundaneId <= 0) {
            return;
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$uid}, end_reason = 'legend'
             WHERE (mundane_id = {$mundaneId} OR maker_id = {$mundaneId}) AND ended_at IS NULL"
        );
    }

    /** @return array<string, mixed>|null a court line's recipient, regalia maker and status */
    private static function courtLine(int $courtAwardId): ?array
    {
        $row = self::rows(
            'SELECT mundane_id, IFNULL(regalia_maker_id, 0) AS regalia_maker_id, regalia_status, status FROM '
            . DB_PREFIX . 'court_award WHERE court_award_id = ' . $courtAwardId
        )[0] ?? null;
        if ($row !== null) {
            $row['mundane_id'] = (int) $row['mundane_id'];
        }

        return $row;
    }

    /**
     * Garment keys as sent, known ones only, once each, in catalog order.
     *
     * @param array<mixed> $garments
     * @return list<string>
     */
    private static function garmentKeys(array $garments): array
    {
        $sent = array_filter($garments, 'is_string');

        return array_values(array_filter(
            array_keys(RegaliaCatalog::GARMENTS),
            static fn (string $key): bool => in_array($key, $sent, true)
        ));
    }

    /**
     * The backstop for every court hook: end the not-ended court assignments in
     * $scope (a trusted condition on alias a) whose line is gone, cancelled,
     * complete, not needed or now names another maker. ended_by 0: the court
     * did it.
     */
    private static function endStaleCourtAssignments(string $scope): void
    {
        self::write(
            'UPDATE ' . DB_PREFIX . 'regalia_assignment a
             LEFT JOIN ' . DB_PREFIX . "court_award ca ON ca.court_award_id = a.court_award_id
             SET a.end_reason = CASE
                     WHEN ca.court_award_id IS NULL THEN 'court_removed'
                     WHEN ca.status = 'cancelled' THEN 'court_cancelled'
                     WHEN ca.regalia_status = " . Court::REGALIA_COMPLETE . " THEN 'done'
                     WHEN ca.regalia_status = " . Court::REGALIA_NOT_NEEDED . " THEN 'not_needed'
                     ELSE 'maker_changed' END,
                 a.ended_at = NOW(), a.ended_by = 0
             WHERE ({$scope}) AND a.court_award_id > 0 AND a.ended_at IS NULL
               AND (ca.court_award_id IS NULL OR ca.status = 'cancelled' OR ca.regalia_status IN (" . self::FINISHED . ")
                    OR IFNULL(ca.regalia_maker_id, 0) <> a.maker_id)"
        );
    }

    /** @return array<string, mixed>|null an assignment row, ended or not */
    private static function assignmentRow(int $assignmentId): ?array
    {
        return self::rows(
            'SELECT assignment_id, mundane_id, maker_id, garment, court_award_id, ended_at FROM '
            . DB_PREFIX . 'regalia_assignment WHERE assignment_id = ' . $assignmentId
        )[0] ?? null;
    }

    /**
     * The assignment, when $uid may renew or remove it (CanAssign over its
     * recipient); null otherwise, including when it does not exist.
     *
     * @return array<string, mixed>|null
     */
    private static function managedAssignment(int $uid, int $assignmentId): ?array
    {
        $row = $uid > 0 && $assignmentId > 0 ? self::assignmentRow($assignmentId) : null;

        return $row !== null && self::access($uid, (int) $row['mundane_id'])['CanAssign'] ? $row : null;
    }

    /**
     * End a not-ended assignment, keeping who and why. Status 1 if it had
     * already ended.
     *
     * @param array<string, mixed> $row an assignmentRow()
     * @return array{Status: int, Error?: string}
     */
    private static function endAssignment(array $row, int $uid, string $reason): array
    {
        if ($row['ended_at'] !== null) {
            return self::refuse(1, 'That assignment has already ended.');
        }
        self::write(
            'UPDATE ' . DB_PREFIX . "regalia_assignment
             SET ended_at = NOW(), ended_by = {$uid}, end_reason = " . self::quote($reason) . '
             WHERE assignment_id = ' . (int) $row['assignment_id'] . ' AND ended_at IS NULL'
        );

        return ['Status' => 0];
    }

    /**
     * access()'s CanAssign, by reads alone: an officer over the player, or a
     * coordinator over them in good standing; never over their own profile or
     * a Legend's.
     */
    private static function canAssign(int $viewer, int $playerId): bool
    {
        if ($viewer <= 0 || $playerId <= 0 || $viewer === $playerId) {
            return false;
        }
        $player = self::mundaneRow($playerId);
        if ($player === null || (int) $player['is_legend'] !== 0) {
            return false;
        }

        return self::officerOver($viewer, $player)
            || (self::inGoodStanding(self::mundaneRow($viewer)) && self::coordinatorOver($viewer, $player));
    }

    /** @param array<string, mixed> $player a mundaneRow() */
    private static function officerOver(int $uid, array $player): bool
    {
        $auth = Ork3::$Lib->authorization;
        $parkId = (int) $player['park_id'];
        $kingdomId = (int) $player['kingdom_id'];
        if ($parkId > 0) {
            return (bool) $auth->HasAuthority($uid, AUTH_PARK, $parkId, AUTH_EDIT);
        }

        return $kingdomId > 0 && (bool) $auth->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT);
    }

    /**
     * A coordinator row for the player's kingdom or its parent, held by a
     * coordinator who is still a player of the row's kingdom or of one of its
     * principalities, and not a Legend. A coordinator who moves away keeps the
     * row but it grants nothing until they return. Standing is the caller's
     * check.
     *
     * @param array<string, mixed> $player a mundaneRow()
     */
    private static function coordinatorOver(int $uid, array $player): bool
    {
        $kingdomId = (int) $player['kingdom_id'];
        if ($kingdomId <= 0) {
            return false;
        }

        return (bool) self::rows(
            'SELECT 1 FROM ' . DB_PREFIX . 'regalia_coordinator c
             JOIN ' . DB_PREFIX . 'mundane cm ON cm.mundane_id = c.mundane_id
             LEFT JOIN ' . DB_PREFIX . "kingdom ck ON ck.kingdom_id = cm.kingdom_id
             WHERE c.mundane_id = {$uid} AND cm.is_legend = 0
               AND (c.kingdom_id = {$kingdomId}
                    OR c.kingdom_id = (SELECT k.parent_kingdom_id FROM " . DB_PREFIX . "kingdom k
                                       WHERE k.kingdom_id = {$kingdomId} AND k.parent_kingdom_id > 0))
               AND (cm.kingdom_id = c.kingdom_id OR ck.parent_kingdom_id = c.kingdom_id)
             LIMIT 1"
        );
    }

    /** @param array<string, mixed>|null $row a mundaneRow() */
    private static function inGoodStanding(?array $row): bool
    {
        return $row !== null && (int) $row['penalty_box'] === 0 && (int) $row['suspended'] === 0;
    }

    /** @return array<string, mixed>|null the player's current home and standing */
    private static function mundaneRow(int $mundaneId): ?array
    {
        return self::rows(
            'SELECT mundane_id, persona, park_id, kingdom_id, is_legend, penalty_box, suspended FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId
        )[0] ?? null;
    }

    /** @return list<array{MundaneId: int, Persona: string}> */
    private static function people(string $sql): array
    {
        return array_map(
            static fn (array $row): array => ['MundaneId' => (int) $row['mundane_id'], 'Persona' => (string) $row['persona']],
            self::rows($sql)
        );
    }

    /**
     * One typed value as the columns it stores. 'delete' for a blank; 'Error'
     * for a value the field can't take.
     *
     * @param array<string, mixed> $field a RegaliaCatalog field
     * @return array{delete?: true, length_cm?: ?string, text_value?: ?string, Error?: string}
     */
    private static function parse(array $field, mixed $raw, string $unit): array
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return ['Error' => $field['label'] . ': that value could not be read.'];
        }
        // A browser posts a line break as two characters and counts it as one.
        $raw = trim(str_replace("\r\n", "\n", $raw));
        if ($raw === '') {
            return ['delete' => true];
        }
        if ($field['kind'] === 'length') {
            $cm = RegaliaCatalog::toCm($raw, $unit);
            if ($cm === null) {
                $places = $unit === 'in' ? 'three' : 'two';
                return ['Error' => $field['label'] . ": enter a number above zero and below 1000, with up to {$places} decimal places."];
            }
            return ['length_cm' => $cm, 'text_value' => null];
        }
        if ($field['kind'] === 'choice') {
            if (!isset($field['choices'][$raw])) {
                return ['Error' => $field['label'] . ': please pick one of the choices.'];
            }
        } elseif (mb_strlen($raw, 'UTF-8') > self::MAX_TEXT_CHARS) {
            return ['Error' => $field['label'] . ': at most ' . self::MAX_TEXT_CHARS . ' characters.'];
        }

        return ['length_cm' => null, 'text_value' => $raw];
    }

    /**
     * Write the profile row if it is new or differs.
     *
     * @param array<string, mixed>|null $stored the row as it is now
     */
    private static function writeProfile(int $playerId, ?array $stored, string $silhouette, string $unit): void
    {
        if ($stored !== null && $stored['silhouette'] === $silhouette && $stored['unit'] === $unit) {
            return;
        }
        $silhouette = self::quote($silhouette);
        $unit = self::quote($unit);
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_profile (mundane_id, silhouette, unit, updated_at)
             VALUES ({$playerId}, {$silhouette}, {$unit}, NOW())
             ON DUPLICATE KEY UPDATE silhouette = {$silhouette}, unit = {$unit}, updated_at = NOW()"
        );
    }

    /**
     * Apply parsed values, skipping any that match what is stored.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, array<string, mixed>> $parsed field key => parse() result
     */
    private static function writeValues(int $playerId, array $catalog, array $parsed): void
    {
        $rows = self::valueRows($playerId);
        foreach ($parsed as $key => $value) {
            $stored = $rows[$key] ?? null;
            $where = "mundane_id = {$playerId} AND field_key = " . self::quote($key);
            if (isset($value['delete'])) {
                if ($stored !== null) {
                    self::write('DELETE FROM ' . DB_PREFIX . "regalia_value WHERE {$where}");
                }
                continue;
            }
            $column = $catalog[$key]['kind'] === 'length' ? 'length_cm' : 'text_value';
            if ($stored !== null && $stored[$column] !== null && (string) $stored[$column] === $value[$column]) {
                continue;
            }
            $cm = $value['length_cm'] === null ? 'NULL' : self::quote($value['length_cm']);
            $text = $value['text_value'] === null ? 'NULL' : self::quote($value['text_value']);
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'regalia_value (mundane_id, field_key, length_cm, text_value, updated_at)
                 VALUES (' . $playerId . ', ' . self::quote($key) . ", {$cm}, {$text}, NOW())
                 ON DUPLICATE KEY UPDATE length_cm = {$cm}, text_value = {$text}, updated_at = NOW()"
            );
        }
    }

    /** @return array<string, mixed>|null */
    private static function profileRow(int $playerId): ?array
    {
        return self::rows('SELECT silhouette, unit FROM ' . DB_PREFIX . 'regalia_profile WHERE mundane_id = ' . $playerId)[0] ?? null;
    }

    /** @return array<string, array<string, mixed>> stored rows by field key */
    private static function valueRows(int $playerId): array
    {
        $rows = self::rows(
            'SELECT field_key, length_cm, text_value, updated_at FROM ' . DB_PREFIX . 'regalia_value WHERE mundane_id = ' . $playerId
        );

        return array_column($rows, null, 'field_key');
    }

    /**
     * Run $work with the connection speaking utf8mb4, then put the charset back
     * exactly as it was, even when $work throws. The app's connection is `utf8`
     * (three bytes a character), which turns an emoji into question marks; the
     * regalia tables are utf8mb4. As in Legend::asUtf8mb4().
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private static function asUtf8mb4(callable $work)
    {
        global $DB;
        $prior = (string) (self::rows('SELECT @@character_set_client AS cs')[0]['cs'] ?? '');
        if (!preg_match('/^[a-z0-9_]+$/', $prior)) {
            throw new RuntimeException('unknown connection charset');
        }
        $prior = $prior === 'utf8mb3' ? 'utf8' : $prior;
        self::write("SET NAMES 'utf8mb4'");
        try {
            return $work();
        } finally {
            $DB->Clear();
            $DB->Execute("SET NAMES '{$prior}'");
            $DB->Clear();
        }
    }

    /**
     * Run $work in a transaction holding the player's row, so two saves of one
     * profile take turns. Anything but Status 0 rolls back, and so does a
     * failure anywhere.
     *
     * @param callable(): array $work
     */
    private static function transaction(int $playerId, callable $work): array
    {
        global $DB;
        $DB->BeginTrans();
        try {
            $player = self::rows('SELECT 1 FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $playerId . ' FOR UPDATE');
            $result = $player ? $work() : self::refuse(1, 'Player not found.');
            if ($result['Status'] !== 0) {
                $DB->RollbackTrans();
                return $result;
            }
            if (!$DB->CommitTrans()) {
                throw new RuntimeException('commit failed');
            }
        } catch (Throwable $e) {
            $DB->RollbackTrans();
            // The message can carry what the player typed, so only the player is logged.
            error_log('Regalia: rolled back for player ' . $playerId . ' (' . get_class($e) . ')');
            return self::refuse(1, 'That could not be saved, so nothing was changed. Please try again.');
        }
        return $result;
    }

    /**
     * A SELECT as rows. A failed read throws rather than reading as empty.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(string $sql): array
    {
        global $DB;
        $DB->Clear();
        $rs = $DB->DataSet($sql);
        if (!$rs || !in_array($rs->__ERROR[0][1], ['00000', null], true)) {
            throw new RuntimeException('read failed: ' . $sql);
        }
        $rows = [];
        while ($rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }

    /** Run a write, throwing if it fails. Execute() would swallow the failure. */
    private static function write(string $sql): void
    {
        global $DB;
        $DB->Clear();
        if (!$DB->ExecuteChecked($sql)) {
            throw new RuntimeException('write failed: ' . $sql);
        }
    }

    /** A string as a quoted SQL literal. */
    private static function quote(string $value): string
    {
        return "'" . str_replace(["'", '\\'], ["''", '\\\\'], $value) . "'";
    }

    /** @return array{Status: int, Error: string} */
    private static function refuse(int $status, string $error): array
    {
        return ['Status' => $status, 'Error' => $error];
    }

    /** @return array{Status: int, Error: string, Field: string} */
    private static function invalid(string $field, string $error): array
    {
        return self::refuse(1, $error) + ['Field' => $field];
    }
}

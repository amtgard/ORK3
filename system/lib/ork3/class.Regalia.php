<?php

/**
 * Regalia: Regalia Preferences, the measurement and style profile a player
 * keeps for regalia makers. This class holds all of the feature's SQL; the
 * pieces and fields are in RegaliaCatalog and the length units in
 * RegaliaLength.
 *
 * Only a profile's owner, while not a Legend, writes it (save(), recheck(),
 * clearAll(); a merge moves one). Writes answer ['Status' => 0], or Status 1
 * for a bad request (with the offending input in 'Field' when one value is at
 * fault), 2 for a value that needs a second look and 3 for not authorized, with
 * the reason in 'Error'.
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
    /** The longest note, in characters. */
    public const MAX_TEXT_CHARS = 500;

    /** The longest name of an 'other' piece, in characters. */
    public const MAX_LABEL_CHARS = 60;

    private const DEFAULT_SILHOUETTE = 'straight';

    private const DEFAULT_UNIT = 'in';

    private const UNITS = ['in', 'cm'];

    /** An assignment that still grants: not ended and not expired. */
    private const OPEN = 'ended_at IS NULL AND expires_at > NOW()';

    /** A measurement not checked for this long asks "still right?". */
    private const STALE = 'INTERVAL 12 MONTH';

    /** How long "Not now" hides the starter card. */
    private const CARD_HIDDEN = 'INTERVAL 90 DAY';

    /**
     * The regalia_status values that finish a court line's regalia, as an SQL
     * list: Complete and Not Needed (Court::trackingStatusDefinitions()
     * 'finished'). Neither leaves anything to make, so neither gives access.
     */
    private const FINISHED = Court::REGALIA_COMPLETE . ', ' . Court::REGALIA_NOT_NEEDED;

    /**
     * Save the owner's profile. Only the keys present are touched; a field sent
     * as '' is deleted. Lengths parse in 'Unit' when it is sent, else in the
     * stored unit. A length saved again unchanged only renews its checked date.
     * A color cannot be both liked and avoided: the list being saved wins, and
     * avoid wins when both are sent. One bad value and nothing is written.
     *
     * A length outside the usual range answers Status 2 (nothing written)
     * unless its key is in 'Confirm' or the same value was confirmed before:
     * Field, Question ('unit' or 'range'), Typed ('230 in') and, for 'unit',
     * Suggest ('57 cm').
     *
     * On success: Values (load()'s), Readiness for every piece, Next, and the
     * pieces that became ready (Unlocked) or stopped being ready (Lost).
     *
     * @param array{Silhouette?: string, Unit?: string, NoReminders?: mixed, Fields?: array<string, string>, Confirm?: list<string>} $input
     * @return array<string, mixed>
     */
    public static function save(int $uid, int $playerId, array $input): array
    {
        if ($uid <= 0 || $uid !== $playerId) {
            return self::refuse(3, 'Only the player can change their regalia profile.');
        }

        return self::ownerWrite($playerId, function () use ($playerId, $input): array {
            $profile = self::profileRow($playerId);
            $silhouette = $profile['silhouette'] ?? self::DEFAULT_SILHOUETTE;
            $unit = $profile['unit'] ?? self::DEFAULT_UNIT;
            $noReminders = (int) ($profile['no_reminders'] ?? 0);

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
            if (array_key_exists('NoReminders', $input)) {
                if (!in_array($input['NoReminders'], ['0', '1', 0, 1, false, true], true)) {
                    return self::invalid('NoReminders', 'That choice could not be read.');
                }
                $noReminders = (int) $input['NoReminders'];
            }
            $fields = $input['Fields'] ?? [];
            if (!is_array($fields)) {
                return self::invalid('Fields', 'Those values could not be read.');
            }
            $confirm = $input['Confirm'] ?? [];
            if (!is_array($confirm)) {
                return self::invalid('Confirm', 'Those values could not be read.');
            }

            // Check every value before the first write.
            $catalog = RegaliaCatalog::fields();
            $parsed = [];
            foreach ($fields as $key => $raw) {
                $key = (string) $key;
                if (!isset($catalog[$key])) {
                    return self::invalid($key, 'That is not a regalia field.');
                }
                $value = self::parseField($catalog[$key], $raw, $unit);
                if (isset($value['Error'])) {
                    return self::invalid($key, $value['Error']);
                }
                $parsed[$key] = $value;
            }

            $rows = self::valueRows($playerId);
            foreach ($parsed as $key => &$value) {
                if (!isset($value['units'])) {
                    continue;
                }
                $question = RegaliaCatalog::secondLook($key, $value['units'], $value['unit']);
                $value['confirmed'] = $question === null ? 0 : 1;
                if ($question === null || in_array($key, $confirm, true)
                    || ((int) ($rows[$key]['confirmed'] ?? 0) === 1 && $rows[$key]['length_cm'] === $value['length_cm'])) {
                    continue;
                }
                $reply = [
                    'Status' => 2,
                    'Error' => 'That value is unusual for this measurement.',
                    'Field' => $key,
                    'Question' => $question,
                    'Typed' => RegaliaLength::format($value['units'], $value['unit']) . ' ' . $value['unit'],
                ];
                if ($question === 'unit') {
                    $other = $value['unit'] === 'in' ? 'cm' : 'in';
                    $reply['Suggest'] = RegaliaLength::format(RegaliaLength::swapUnit($value['units'], $value['unit']), $other) . ' ' . $other;
                }

                return $reply;
            }
            unset($value);
            $parsed = self::separateColors($parsed, $rows);

            $before = self::readinessFor(array_keys(RegaliaCatalog::PIECES), self::onFile($rows));
            if (array_key_exists('Silhouette', $input) || array_key_exists('Unit', $input) || array_key_exists('NoReminders', $input)) {
                self::writeProfile($playerId, $profile, $silhouette, $unit, $noReminders);
            }
            self::writeValues($playerId, $catalog, $parsed, $rows);

            $values = self::load($playerId)['Values'];
            $have = array_keys(array_intersect_key($values, RegaliaCatalog::MEASURES));
            $after = self::readinessFor(array_keys(RegaliaCatalog::PIECES), $have);
            $unlocked = $lost = [];
            foreach ($after as $piece => $now) {
                $was = $before[$piece]['State'] === 'ready';
                if ($now['State'] === 'ready' && !$was) {
                    $unlocked[] = $piece;
                } elseif ($was && $now['State'] !== 'ready') {
                    $lost[] = $piece;
                }
            }

            return [
                'Status' => 0,
                'Values' => $values,
                'Readiness' => $after,
                'Next' => RegaliaCatalog::nextMeasure($have),
                'Unlocked' => $unlocked,
                'Lost' => $lost,
            ];
        });
    }

    /**
     * "Yes, all still right": marks checked today every measurement of the
     * caller's that has not been checked for 12 months.
     *
     * @return array{Status: int, Error?: string, Values?: array<string, array<string, mixed>>}
     */
    public static function recheck(int $uid): array
    {
        if ($uid <= 0) {
            return self::refuse(3, 'Only the player can change their regalia profile.');
        }

        return self::ownerWrite($uid, static function () use ($uid): array {
            self::write(
                'UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = NOW()
                 WHERE mundane_id = {$uid} AND field_key IN (" . self::measureList() . ')
                   AND COALESCE(checked_at, updated_at) <= NOW() - ' . self::STALE
            );

            return ['Status' => 0, 'Values' => self::load($uid)['Values']];
        });
    }

    /**
     * Delete every size, color and note of the caller's. Their picked makers,
     * unit and settings stay.
     *
     * @return array<string, mixed>
     */
    public static function clearAll(int $uid): array
    {
        if ($uid <= 0) {
            return self::refuse(3, 'Only the player can change their regalia profile.');
        }

        return self::ownerWrite($uid, static function () use ($uid): array {
            self::write('DELETE FROM ' . DB_PREFIX . "regalia_value WHERE mundane_id = {$uid}");

            return [
                'Status' => 0,
                'Values' => [],
                'Readiness' => self::readinessFor(array_keys(RegaliaCatalog::PIECES), []),
                'Next' => RegaliaCatalog::nextMeasure([]),
            ];
        });
    }

    /**
     * The My Amtgard card: 'none' (no starter size), 'started' (1 or 2 of 3) or
     * 'old' (all three, but a size not checked for 12 months; Last is the oldest
     * such date). Null means no card: a Legend, opted out, hidden, or complete
     * and fresh.
     *
     * @return array{State: 'none'|'started'|'old', Done: int, Last?: string}|null
     */
    public static function starterCard(int $uid): ?array
    {
        $me = $uid > 0 ? self::mundaneRow($uid) : null;
        if ($me === null || (int) $me['is_legend'] !== 0) {
            return null;
        }
        $settings = self::rows(
            'SELECT no_reminders, card_hidden_until >= CURDATE() AS hidden FROM ' . DB_PREFIX . "regalia_profile WHERE mundane_id = {$uid}"
        )[0] ?? [];
        if ((int) ($settings['no_reminders'] ?? 0) !== 0 || (int) ($settings['hidden'] ?? 0) !== 0) {
            return null;
        }
        $rows = self::rows(
            'SELECT field_key, COALESCE(checked_at, updated_at) AS checked,
                    COALESCE(checked_at, updated_at) <= NOW() - ' . self::STALE . ' AS stale
             FROM ' . DB_PREFIX . "regalia_value WHERE mundane_id = {$uid} AND length_cm IS NOT NULL
               AND field_key IN (" . self::measureList() . ')'
        );
        $done = count(array_intersect(RegaliaCatalog::STARTER, array_column($rows, 'field_key')));
        if ($done < count(RegaliaCatalog::STARTER)) {
            return ['State' => $done === 0 ? 'none' : 'started', 'Done' => $done];
        }
        $old = array_column(array_filter($rows, static fn (array $row): bool => (int) $row['stale'] === 1), 'checked');

        return $old ? ['State' => 'old', 'Done' => $done, 'Last' => substr((string) min($old), 0, 10)] : null;
    }

    /** "Not now": hide the starter card for 90 days. */
    public static function hideCard(int $uid): array
    {
        if ($uid <= 0 || self::mundaneRow($uid) === null) {
            return self::refuse(3, 'Sign in to change this.');
        }
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_profile (mundane_id, card_hidden_until)
             VALUES ({$uid}, CURDATE() + " . self::CARD_HIDDEN . ')
             ON DUPLICATE KEY UPDATE card_hidden_until = CURDATE() + ' . self::CARD_HIDDEN
        );

        return ['Status' => 0];
    }

    /**
     * A player's whole profile. UNFILTERED: it answers for any player and
     * checks nothing, so only the access gate in this class (and tests) may call
     * it. Never forward it from a model, page or endpoint.
     *
     * Values holds only the fields the player has filled in, in catalog order;
     * a stored key or option the catalog does not list is left out. Value is in
     * the profile's unit for a length, the choice key(s) for a choice (a multi
     * joined by commas) and the text as typed otherwise; Cm and Other (the
     * length in the other unit) are set for lengths only. A failed read throws.
     *
     * @return array{Silhouette: string, Unit: string, Values: array<string, array{Value: string, Cm: ?string, Other: ?string, UpdatedAt: string, CheckedAt: string, Confirmed: bool}>}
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
                $row = $rows[$key];
                $value = null;
                $cm = $other = null;
                if ($field['kind'] === 'length') {
                    if ($row['length_cm'] !== null) {
                        $cm = (string) $row['length_cm'];
                        $units = RegaliaLength::fromCm($cm);
                        $value = RegaliaLength::format($units, $unit);
                        $other = RegaliaLength::format($units, $unit === 'in' ? 'cm' : 'in');
                    }
                } elseif ($row['text_value'] !== null) {
                    $value = (string) $row['text_value'];
                    if ($field['kind'] === 'choice' && !isset($field['options'][$value])) {
                        $value = null;
                    } elseif ($field['kind'] === 'multi') {
                        $value = implode(',', self::knownOptions($field, explode(',', $value))) ?: null;
                    }
                }
                if ($value === null) {
                    continue;
                }
                $values[$key] = [
                    'Value' => $value,
                    'Cm' => $cm,
                    'Other' => $other,
                    'UpdatedAt' => (string) $row['updated_at'],
                    'CheckedAt' => (string) ($row['checked_at'] ?? $row['updated_at']),
                    'Confirmed' => (int) $row['confirmed'] === 1,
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
     * - a maker with an open job for the player: 'assigned', for those pieces
     *   only;
     * - otherwise 'none'.
     *
     * Coordinator, picked-maker and assignment rows count only while the viewer
     * is neither penalty-boxed nor suspended. Pieces lists the pieces whose
     * fields the viewer may read (every piece for 'owner' and 'full', the
     * union of open jobs for 'assigned'). CanAssign is for
     * officers and coordinators, never over their own profile. A failed read
     * throws; it never grants.
     *
     * @return array{Level: 'owner'|'full'|'assigned'|'none', Via: string, Pieces: list<string>, CanEdit: bool, CanAssign: bool}
     */
    public static function access(int $viewer, int $playerId): array
    {
        $none = ['Level' => 'none', 'Via' => '', 'Pieces' => [], 'CanEdit' => false, 'CanAssign' => false];
        if ($viewer <= 0 || $playerId <= 0) {
            return $none;
        }
        $player = self::mundaneRow($playerId);
        if ($player === null || (int) $player['is_legend'] !== 0) {
            return $none;
        }
        $all = array_keys(RegaliaCatalog::PIECES);
        if ($viewer === $playerId) {
            return ['Level' => 'owner', 'Via' => 'owner', 'Pieces' => $all, 'CanEdit' => true, 'CanAssign' => false];
        }
        if (self::officerOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'officer', 'Pieces' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        $viewerRow = self::mundaneRow($viewer);
        if (!self::inGoodStanding($viewerRow)) {
            return $none;
        }
        if (self::coordinatorOver($viewer, $player)) {
            return ['Level' => 'full', 'Via' => 'coordinator', 'Pieces' => $all, 'CanEdit' => false, 'CanAssign' => true];
        }
        if (self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_maker WHERE mundane_id = {$playerId} AND maker_id = {$viewer}")) {
            return ['Level' => 'full', 'Via' => 'maker', 'Pieces' => $all, 'CanEdit' => false, 'CanAssign' => false];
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
            'SELECT DISTINCT piece FROM ' . DB_PREFIX . "regalia_assignment
             WHERE mundane_id = {$playerId} AND maker_id = {$viewer} AND " . self::OPEN
        ), 'piece');
        $pieces = array_values(array_intersect($all, $open));
        if ($pieces) {
            return ['Level' => 'assigned', 'Via' => 'assignment', 'Pieces' => $pieces, 'CanEdit' => false, 'CanAssign' => false];
        }

        return $none;
    }

    /**
     * The profile as $viewer may see it. THE ONLY READ PATH any page or
     * endpoint may use: it asks access() and returns only the permitted
     * fields. VisibleKeys lists every field key the viewer may read, filled in
     * or not, and Readiness covers the visible pieces. The owner also gets Next,
     * NoReminders and Stale (measurements not checked for 12 months). Status 3
     * when the viewer may see nothing.
     *
     * @return array{Status: int, Error?: string, Access?: array, Player?: array{MundaneId: int, Persona: string, KingdomId: int}, Silhouette?: string, Unit?: string, VisibleKeys?: list<string>, Values?: array<string, array<string, mixed>>, Readiness?: array<string, array<string, mixed>>, Next?: ?string, NoReminders?: bool, Stale?: list<string>}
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
        $visible = $access['Level'] === 'assigned'
            ? RegaliaCatalog::fieldsFor($access['Pieces'])
            : array_keys(RegaliaCatalog::fields());
        $values = array_intersect_key($profile['Values'], array_flip($visible));
        $have = array_keys(array_intersect_key($values, RegaliaCatalog::MEASURES));
        $view = [
            'Status' => 0,
            'Access' => $access,
            'Player' => ['MundaneId' => $playerId, 'Persona' => (string) $player['persona'], 'KingdomId' => (int) $player['kingdom_id']],
            'Silhouette' => $profile['Silhouette'],
            'Unit' => $profile['Unit'],
            'VisibleKeys' => $visible,
            'Values' => $values,
            'Readiness' => self::readinessFor($access['Pieces'], $have),
        ];
        if ($access['Level'] === 'owner') {
            $view['Next'] = RegaliaCatalog::nextMeasure($have);
            $view['NoReminders'] = (int) (self::profileRow($playerId)['no_reminders'] ?? 0) === 1;
            $view['Stale'] = array_keys(array_filter(
                array_intersect_key($values, RegaliaCatalog::MEASURES),
                static fn (array $value): bool => strtotime($value['CheckedAt']) <= strtotime('-12 months')
            ));
        }

        return $view;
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
     * Give $makerId a manual job: make one piece for $playerId. Only an officer
     * or coordinator over the recipient (access() CanAssign) may, so never the
     * recipient. $label names an 'other' piece; $note is for the maker. Status 1
     * for an unknown piece; an over-long label or note; or the recipient, the
     * person assigning, a Legend, an unknown player or one suspended or
     * penalty-boxed as the maker.
     *
     * A job already open for the same player, maker and piece is returned as it
     * is, not extended (a new label or note replaces the old). A new row expires
     * six months from now. The maker, and only the maker, is notified, unless
     * they already had open access to that piece from another job.
     *
     * @return array{Status: int, Error?: string, AssignmentId?: int}
     */
    public static function assign(int $uid, int $playerId, int $makerId, string $piece, string $label = '', string $note = ''): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return self::refuse(3, 'Only an officer or regalia coordinator over this player can assign a maker.');
        }
        if (!isset(RegaliaCatalog::PIECES[$piece])) {
            return self::refuse(1, 'Please choose a piece.');
        }
        $label = trim($label);
        $note = trim(str_replace("\r\n", "\n", $note));
        if (!mb_check_encoding($label, 'UTF-8') || !mb_check_encoding($note, 'UTF-8')
            || mb_strlen($label, 'UTF-8') > self::MAX_LABEL_CHARS || mb_strlen($note, 'UTF-8') > self::MAX_TEXT_CHARS) {
            return self::refuse(1, 'The name or note is too long.');
        }
        $why = self::makerRefusal($uid, $playerId, $makerId);
        if ($why !== null) {
            return self::refuse(1, $why);
        }

        $notify = false;
        $result = self::transaction($playerId, static function () use ($uid, $playerId, $makerId, $piece, $label, $note, &$notify): array {
            [$id, $notify] = self::asUtf8mb4(static fn (): array => self::insertJob($uid, $playerId, $makerId, $piece, $label, $note));

            return ['Status' => 0, 'AssignmentId' => $id];
        });

        if ($notify && $result['Status'] === 0) {
            self::notifyAssigned($playerId, $makerId, $piece, $label);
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
     * The writes of assign(), once it has checked who may assign what: the open
     * manual job, or a new one. Opens no transaction (the caller holds the
     * recipient's row); throws on failure.
     *
     * @return array{int, bool} the job id, and whether the maker should be told
     */
    private static function insertJob(int $uid, int $playerId, int $makerId, string $piece, string $label, string $note): array
    {
        $quoted = self::quote($piece);
        $same = "mundane_id = {$playerId} AND maker_id = {$makerId} AND piece = {$quoted} AND " . self::OPEN;
        $openId = static fn (): int => (int) (self::rows(
            'SELECT MAX(assignment_id) AS id FROM ' . DB_PREFIX . "regalia_assignment WHERE {$same} AND item_id = 0 AND court_award_id = 0"
        )[0]['id'] ?? 0);

        $id = $openId();
        if ($id > 0) {
            $sets = array_filter([
                $label !== '' ? 'label = ' . self::quote($label) : '',
                $note !== '' ? 'note = ' . self::quote($note) : '',
            ]);
            if ($sets) {
                self::write('UPDATE ' . DB_PREFIX . 'regalia_assignment SET ' . implode(', ', $sets) . " WHERE assignment_id = {$id}");
            }

            return [$id, false];
        }
        $notify = !self::rows('SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment WHERE {$same} LIMIT 1");
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_assignment
             (mundane_id, maker_id, piece, court_award_id, item_id, label, note, created_by, created_at, expires_at)
             VALUES ({$playerId}, {$makerId}, {$quoted}, 0, 0, " . self::quote($label) . ', ' . self::quote($note) . ", {$uid}, NOW(), NOW() + INTERVAL 6 MONTH)"
        );
        // Read back by value: lastInsertId() is not trusted here.
        $id = $openId();
        if ($id <= 0) {
            throw new RuntimeException('job not stored');
        }

        return [$id, $notify];
    }

    /** Tell the maker, and only the maker, of a new job. */
    private static function notifyAssigned(int $playerId, int $makerId, string $piece, string $label): void
    {
        $persona = (string) (self::mundaneRow($playerId)['persona'] ?? '');
        Ork3::$Lib->notification->Add(
            $makerId,
            'regalia_assigned',
            mb_substr("You've been asked to make regalia for {$persona}: " . RegaliaCatalog::pieceName($piece, $label)
                . '. Please keep it a surprise.', 0, 400, 'UTF-8'),
            (defined('UIR') ? UIR : '') . 'Regalia/work'
        );
    }

    /**
     * Give a not-ended assignment, expired or not, six more months from now.
     * Only an officer or coordinator over the recipient; the maker cannot.
     * Status 1 when another open job has the same player, maker, piece and
     * item, so two rows never grant the same thing.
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
               AND piece = ' . self::quote((string) $row['piece']) . ' AND item_id = ' . (int) $row['item_id'] . '
               AND court_award_id = ' . (int) $row['court_award_id'] . "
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
     * The maker says the job is finished. Only its maker may. That one job ends
     * as 'done'; another open job for the same piece keeps its own access. A
     * court line left with no not-ended job has its regalia tracking become
     * Complete, unless it is already finished; row_version moves with it, so a
     * planner still showing the old status cannot save over it.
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
        $line = (int) $row['court_award_id'];

        return self::transaction((int) $row['mundane_id'], static function () use ($uid, $assignmentId, $line): array {
            self::write(
                'UPDATE ' . DB_PREFIX . "regalia_assignment SET ended_at = NOW(), ended_by = {$uid}, end_reason = 'done'
                 WHERE assignment_id = {$assignmentId} AND ended_at IS NULL"
            );
            if ($line > 0 && !self::rows(
                'SELECT 1 FROM ' . DB_PREFIX . "regalia_assignment WHERE court_award_id = {$line} AND ended_at IS NULL LIMIT 1"
            )) {
                self::write('UPDATE ' . DB_PREFIX . 'court_award SET regalia_status = ' . Court::REGALIA_COMPLETE . ", row_version = row_version + 1
                     WHERE court_award_id = {$line} AND regalia_status NOT IN (" . self::FINISHED . ')');
            }

            return ['Status' => 0];
        });
    }

    /**
     * End this court line's open jobs when the line is gone ('court_removed'),
     * cancelled ('court_cancelled'), its regalia tracking is Complete ('done')
     * or Not Needed ('not_needed'), or its maker differs ('maker_changed').
     * Never reopens anything.
     */
    public static function syncCourtAward(int $courtAwardId): void
    {
        self::syncCourtAwards([$courtAwardId]);
    }

    /**
     * syncCourtAward() for several lines in one statement.
     *
     * @param list<int> $courtAwardIds
     */
    public static function syncCourtAwards(array $courtAwardIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $courtAwardIds), static fn (int $id): bool => $id > 0)));
        if ($ids) {
            self::endStaleCourtAssignments('a.court_award_id IN (' . implode(',', $ids) . ')');
        }
    }

    /**
     * The player's not-ended jobs, expired ones included and flagged, for an
     * officer or coordinator over the player. Empty for anyone else, the player
     * above all: the recipient never sees their jobs.
     *
     * @return list<array{AssignmentId: int, MakerId: int, MakerPersona: string, Piece: string, Label: string, Name: string, Note: string, ExpiresAt: string, Expired: bool}>
     */
    public static function listForPlayer(int $uid, int $playerId): array
    {
        if (!self::access($uid, $playerId)['CanAssign']) {
            return [];
        }
        self::endStaleCourtAssignments("a.mundane_id = {$playerId}");
        $rows = self::asUtf8mb4(static fn (): array => self::rows(
            'SELECT a.assignment_id, a.maker_id, m.persona, a.piece, a.label, a.note, a.expires_at, a.expires_at <= NOW() AS expired
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.maker_id
             WHERE a.mundane_id = {$playerId} AND a.ended_at IS NULL AND m.is_legend = 0
             ORDER BY a.expires_at, a.assignment_id"
        ));

        return array_map(static fn (array $row): array => [
            'AssignmentId' => (int) $row['assignment_id'],
            'MakerId' => (int) $row['maker_id'],
            'MakerPersona' => (string) $row['persona'],
            'Piece' => (string) $row['piece'],
            'Label' => (string) $row['label'],
            'Name' => RegaliaCatalog::pieceName((string) $row['piece'], (string) $row['label']),
            'Note' => (string) $row['note'],
            'ExpiresAt' => (string) $row['expires_at'],
            'Expired' => (int) $row['expired'] === 1,
        ], $rows);
    }

    /**
     * A maker's work list: open jobs and the players who picked them, Legends
     * left out. Empty for a penalty-boxed or suspended maker.
     *
     * @return array{Assigned: list<array{AssignmentId: int, MundaneId: int, Persona: string, Piece: string, Label: string, Name: string, Note: string, ExpiresAt: string}>, PickedBy: list<array{MundaneId: int, Persona: string}>}
     */
    public static function workFor(int $uid): array
    {
        $empty = ['Assigned' => [], 'PickedBy' => []];
        $me = $uid > 0 ? self::mundaneRow($uid) : null;
        if (!self::inGoodStanding($me) || (int) $me['is_legend'] !== 0) {
            return $empty;
        }
        self::endStaleCourtAssignments("a.maker_id = {$uid}");
        $rows = self::asUtf8mb4(static fn (): array => self::rows(
            'SELECT a.assignment_id, a.mundane_id, m.persona, a.piece, a.label, a.note, a.expires_at
             FROM ' . DB_PREFIX . 'regalia_assignment a
             JOIN ' . DB_PREFIX . "mundane m ON m.mundane_id = a.mundane_id
             WHERE a.maker_id = {$uid} AND a.ended_at IS NULL AND a.expires_at > NOW() AND m.is_legend = 0
             ORDER BY m.persona, a.assignment_id"
        ));

        return [
            'Assigned' => array_map(static fn (array $row): array => [
                'AssignmentId' => (int) $row['assignment_id'],
                'MundaneId' => (int) $row['mundane_id'],
                'Persona' => (string) $row['persona'],
                'Piece' => (string) $row['piece'],
                'Label' => (string) $row['label'],
                'Name' => RegaliaCatalog::pieceName((string) $row['piece'], (string) $row['label']),
                'Note' => (string) $row['note'],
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
              AND b.piece = a.piece AND b.item_id = a.item_id AND b.court_award_id = a.court_award_id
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
            'SELECT assignment_id, mundane_id, maker_id, piece, item_id, court_award_id, ended_at FROM '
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
     * for a value the field can't take. A length also carries its units and the
     * unit it was typed in.
     *
     * @param array<string, mixed> $field a RegaliaCatalog field
     * @return array{delete?: true, length_cm?: ?string, text_value?: ?string, units?: int, unit?: string, Error?: string}
     */
    private static function parseField(array $field, mixed $raw, string $unit): array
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
            $units = RegaliaLength::parse($raw, $unit);
            if ($units === null) {
                return ['Error' => preg_match('~^\d{2,}/\d+~', $raw)
                    ? 'Put a space before the fraction, like 22 1/2.'
                    : 'I could not read that. Try 22 1/2 or 22.5.'];
            }

            return ['length_cm' => RegaliaLength::toCm($units), 'text_value' => null, 'units' => $units, 'unit' => RegaliaLength::unitOf($raw, $unit)];
        }
        if ($field['kind'] === 'choice') {
            if (!isset($field['options'][$raw])) {
                return ['Error' => $field['label'] . ': please pick one of the choices.'];
            }
        } elseif ($field['kind'] === 'multi') {
            $sent = array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== '');
            if (array_diff($sent, array_keys($field['options']))) {
                return ['Error' => $field['label'] . ': please pick from the list.'];
            }
            $chosen = self::knownOptions($field, $sent);
            if (count($chosen) > $field['max']) {
                return ['Error' => $field['label'] . ': choose at most ' . $field['max'] . '.'];
            }

            return $chosen ? ['length_cm' => null, 'text_value' => implode(',', $chosen)] : ['delete' => true];
        } elseif (mb_strlen($raw, 'UTF-8') > $field['max']) {
            return ['Error' => $field['label'] . ': at most ' . $field['max'] . ' characters.'];
        }

        return ['length_cm' => null, 'text_value' => $raw];
    }

    /**
     * The listed options among $sent, once each, in catalog order.
     *
     * @param array<string, mixed> $field a multi field
     * @param array<mixed> $sent
     * @return list<string>
     */
    private static function knownOptions(array $field, array $sent): array
    {
        return array_values(array_filter(array_keys($field['options']), static fn (string $key): bool => in_array($key, $sent, true)));
    }

    /**
     * A color cannot be both liked and avoided: the list being saved wins
     * (avoid, when both are), and the color leaves the other one.
     *
     * @param array<string, array<string, mixed>> $parsed
     * @param array<string, array<string, mixed>> $rows stored values
     * @return array<string, array<string, mixed>>
     */
    private static function separateColors(array $parsed, array $rows): array
    {
        $winner = isset($parsed['avoid_colors']) ? 'avoid_colors' : (isset($parsed['fav_colors']) ? 'fav_colors' : null);
        if ($winner === null || isset($parsed[$winner]['delete'])) {
            return $parsed;
        }
        $loser = $winner === 'avoid_colors' ? 'fav_colors' : 'avoid_colors';
        $current = isset($parsed[$loser]) ? ($parsed[$loser]['text_value'] ?? '') : (string) ($rows[$loser]['text_value'] ?? '');
        $keep = array_diff(explode(',', $current), explode(',', $parsed[$winner]['text_value']));
        if ($current !== '' && implode(',', $keep) !== $current) {
            $parsed[$loser] = $keep ? ['length_cm' => null, 'text_value' => implode(',', $keep)] : ['delete' => true];
        }

        return $parsed;
    }

    /**
     * Write the profile row if it is new or differs.
     *
     * @param array<string, mixed>|null $stored the row as it is now
     */
    private static function writeProfile(int $playerId, ?array $stored, string $silhouette, string $unit, int $noReminders): void
    {
        if ($stored !== null && $stored['silhouette'] === $silhouette && $stored['unit'] === $unit
            && (int) $stored['no_reminders'] === $noReminders) {
            return;
        }
        $silhouette = self::quote($silhouette);
        $unit = self::quote($unit);
        self::write(
            'INSERT INTO ' . DB_PREFIX . "regalia_profile (mundane_id, silhouette, unit, no_reminders, updated_at)
             VALUES ({$playerId}, {$silhouette}, {$unit}, {$noReminders}, NOW())
             ON DUPLICATE KEY UPDATE silhouette = {$silhouette}, unit = {$unit}, no_reminders = {$noReminders}, updated_at = NOW()"
        );
    }

    /**
     * Apply parsed values. One that matches what is stored only renews its
     * checked date.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, array<string, mixed>> $parsed field key => parseField() result
     * @param array<string, array<string, mixed>> $rows stored values
     */
    private static function writeValues(int $playerId, array $catalog, array $parsed, array $rows): void
    {
        foreach ($parsed as $key => $value) {
            $stored = $rows[$key] ?? null;
            $where = "mundane_id = {$playerId} AND field_key = " . self::quote($key);
            if (isset($value['delete'])) {
                if ($stored !== null) {
                    self::write('DELETE FROM ' . DB_PREFIX . "regalia_value WHERE {$where}");
                }
                continue;
            }
            $confirmed = (int) ($value['confirmed'] ?? 0);
            $column = $catalog[$key]['kind'] === 'length' ? 'length_cm' : 'text_value';
            if ($stored !== null && $stored[$column] !== null && (string) $stored[$column] === $value[$column]) {
                self::write('UPDATE ' . DB_PREFIX . "regalia_value SET checked_at = NOW(), confirmed = {$confirmed} WHERE {$where}");
                continue;
            }
            $cm = $value['length_cm'] === null ? 'NULL' : self::quote($value['length_cm']);
            $text = $value['text_value'] === null ? 'NULL' : self::quote($value['text_value']);
            self::write(
                'INSERT INTO ' . DB_PREFIX . 'regalia_value (mundane_id, field_key, length_cm, text_value, confirmed, updated_at, checked_at)
                 VALUES (' . $playerId . ', ' . self::quote($key) . ", {$cm}, {$text}, {$confirmed}, NOW(), NOW())
                 ON DUPLICATE KEY UPDATE length_cm = {$cm}, text_value = {$text}, confirmed = {$confirmed}, updated_at = NOW(), checked_at = NOW()"
            );
        }
    }

    /** @return array<string, mixed>|null */
    private static function profileRow(int $playerId): ?array
    {
        return self::rows('SELECT silhouette, unit, no_reminders FROM ' . DB_PREFIX . 'regalia_profile WHERE mundane_id = ' . $playerId)[0] ?? null;
    }

    /** @return array<string, array<string, mixed>> stored rows by field key */
    private static function valueRows(int $playerId): array
    {
        $rows = self::rows(
            'SELECT field_key, length_cm, text_value, confirmed, updated_at, checked_at FROM ' . DB_PREFIX . 'regalia_value WHERE mundane_id = ' . $playerId
        );

        return array_column($rows, null, 'field_key');
    }

    /**
     * The measurement keys on file, from valueRows().
     *
     * @param array<string, array<string, mixed>> $rows
     * @return list<string>
     */
    private static function onFile(array $rows): array
    {
        return array_keys(array_intersect_key(
            array_filter($rows, static fn (array $row): bool => $row['length_cm'] !== null),
            RegaliaCatalog::MEASURES
        ));
    }

    /**
     * RegaliaCatalog::readiness() for these pieces.
     *
     * @param list<string> $pieces known piece keys
     * @param list<string> $have measurement keys on file
     * @return array<string, array<string, mixed>>
     */
    private static function readinessFor(array $pieces, array $have): array
    {
        $readiness = [];
        foreach ($pieces as $piece) {
            $readiness[$piece] = RegaliaCatalog::readiness($piece, $have);
        }

        return $readiness;
    }

    /** Every measurement key as a quoted SQL list. */
    private static function measureList(): string
    {
        return implode(',', array_map(static fn (string $key): string => self::quote($key), array_keys(RegaliaCatalog::MEASURES)));
    }

    /**
     * One write to the caller's own profile: under their row lock, so a Legend
     * conversion cannot slip in between, and in utf8mb4.
     *
     * @param callable(): array $work
     */
    private static function ownerWrite(int $playerId, callable $work): array
    {
        return self::transaction($playerId, static function () use ($playerId, $work): array {
            if ((int) (self::mundaneRow($playerId)['is_legend'] ?? 0) !== 0) {
                return self::refuse(3, 'This player is a Legend, so their regalia profile can no longer be changed.');
            }

            return self::asUtf8mb4($work);
        });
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

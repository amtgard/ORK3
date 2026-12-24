<?php

class Award extends Ork3
{
    /** The ladder kind, as OptionGroupLabelFor() names it. */
    private const LADDER_GROUP = 'Ladder Awards';

    public function __construct()
    {
        parent::__construct();
        $this->award = new yapo($this->db, DB_PREFIX . 'award');
    }

    /**
     * Map of ladder award_id => metadata used to detect when a player has already reached
     * the top of that ladder or earned its Master-peerage companion award.
     *
     * Sole order→master source of truth (P3-R2). UI must not fork this map.
     */
    public static function GetLadderMasterMap()
    {
        return [
            21  => ['MasterAwardIds' => [1],   'LadderName' => 'Order of the Rose',    'MasterName' => 'Master Rose',    'MaxRank' => 10],
            22  => ['MasterAwardIds' => [2],   'LadderName' => 'Order of the Smith',   'MasterName' => 'Master Smith',   'MaxRank' => 10],
            23  => ['MasterAwardIds' => [3],   'LadderName' => 'Order of the Lion',    'MasterName' => 'Master Lion',    'MaxRank' => 10],
            24  => ['MasterAwardIds' => [4],   'LadderName' => 'Order of the Owl',     'MasterName' => 'Master Owl',     'MaxRank' => 10],
            25  => ['MasterAwardIds' => [5],   'LadderName' => 'Order of the Dragon',  'MasterName' => 'Master Dragon',  'MaxRank' => 10],
            26  => ['MasterAwardIds' => [6],   'LadderName' => 'Order of the Garber',  'MasterName' => 'Master Garber',  'MaxRank' => 10],
            27  => ['MasterAwardIds' => [12],  'LadderName' => 'Order of the Warrior', 'MasterName' => 'Warlord',        'MaxRank' => 10],
            28  => ['MasterAwardIds' => [7],   'LadderName' => 'Order of the Jovius',  'MasterName' => 'Master Jovius',  'MaxRank' => 10],
            29  => ['MasterAwardIds' => [9],   'LadderName' => 'Order of the Mask',    'MasterName' => 'Master Mask',    'MaxRank' => 10],
            30  => ['MasterAwardIds' => [8],   'LadderName' => 'Order of the Zodiac',  'MasterName' => 'Master Zodiac',  'MaxRank' => 12],
            32  => ['MasterAwardIds' => [10],  'LadderName' => 'Order of the Hydra',   'MasterName' => 'Master Hydra',   'MaxRank' => 10],
            33  => ['MasterAwardIds' => [11],  'LadderName' => 'Order of the Griffin', 'MasterName' => 'Master Griffin', 'MaxRank' => 10],
            239 => ['MasterAwardIds' => [240], 'LadderName' => 'Order of the Crown',   'MasterName' => 'Master Crown',   'MaxRank' => 10],
            243 => ['MasterAwardIds' => [244], 'LadderName' => 'Order of Battle',      'MasterName' => 'Battlemaster',   'MaxRank' => 10],
        ];
    }

    /**
     * The official-ladder 0/1 VALUE (not a predicate) for one row, NULL-proofed.
     *
     * $alias is the optional Custom-Title alias leg: a custom title aliased to a
     * peerage award (e.g. "Knight of the Sword") must read its ladder/peerage/title
     * flags off the alias TARGET, so those queries join a second ork_award row as
     * `alias` and COALESCE it in front of `a`. When the alias leg is absent the
     * COALESCE would degenerate to `a` anyway, so the two-alias form deliberately
     * omits it and emits exactly the SQL it always has.
     *
     * Private on purpose: callers want either LadderSql() (effective) or
     * OfficialLadderSql() (a predicate). Nothing else should spell this out.
     */
    private static function OfficialLadderValueSql(string $a, ?string $alias): string
    {
        return $alias === null
            ? 'IFNULL(' . $a . '.is_ladder, 0)'
            : 'IFNULL(COALESCE(' . $alias . '.is_ladder, ' . $a . '.is_ladder), 0)';
    }

    /**
     * Effective-ladder SQL predicate: a kingdom may raise an award to ladder status,
     * but can never lower an official one. Additive by construction.
     *
     * Sole spelling of "is this a ladder?" for SQL. Do not fork it. Pass $alias to
     * fold in a Custom-Title alias leg rather than hand-rolling a COALESCE (three
     * sites did exactly that and would have silently fallen behind this helper).
     */
    public static function LadderSql(string $ka = 'ka', string $a = 'a', ?string $alias = null): string
    {
        return 'GREATEST(IFNULL(' . $ka . '.is_ladder, 0), ' . self::OfficialLadderValueSql($a, $alias) . ')';
    }

    /**
     * Official-ladder SQL predicate — the 16 Amtgard orders. Cross-kingdom
     * comparisons (the global Ladder Grid) key on this, never on LadderSql().
     *
     * NULL-PROOFED ON PURPOSE. A bare `a.is_ladder = 1` is NULL — not FALSE — for a
     * LEFT JOIN that matched no ork_award row, and NULL under `NOT (...)` stays NULL,
     * so the row is dropped exactly as an INNER join would have dropped it. The Ladder
     * Grid's kingdom-column query hits that case for every pure kingdom award
     * (ka.award_id = 0 links to no ork_award row) and had to inline the safe form by
     * hand. `IFNULL(a.is_ladder, 0) = 1` is identical for every non-NULL row and
     * correctly FALSE for a missing one, so it is strictly safer at every call site.
     */
    public static function OfficialLadderSql(string $a = 'a', ?string $alias = null): string
    {
        return self::OfficialLadderValueSql($a, $alias) . ' = 1';
    }

    /**
     * Resolve an award's maximum rank.
     *
     * Cannot be done in SQL: the official ladders' maxes live in GetLadderMasterMap(),
     * not in the database, and ka.max_level is 0 on every official row — so a SQL-only
     * COALESCE(NULLIF(ka.max_level, 0), 10) would silently demote Zodiac from 12 to 10.
     *
     * @param int $awardId     ork_award.award_id; 0 for a pure kingdom award
     * @param int $kaMaxLevel  ork_kingdomaward.max_level; 0 means unspecified
     */
    public static function MaxRankFor(int $awardId, int $kaMaxLevel = 0): int
    {
        $map = self::GetLadderMasterMap();
        if (isset($map[$awardId]['MaxRank'])) {
            return (int) $map[$awardId]['MaxRank'];
        }
        if ($kaMaxLevel > 0) {
            return min(12, $kaMaxLevel);
        }
        return 10;
    }

    /**
     * Whether the star pill should be offered: the recipient is already at or past
     * the top of this ladder, so further recognition is expressed as an unranked
     * grant rather than an out-of-range rank number.
     */
    public static function OffersStar(int $awardId, int $kaMaxLevel, int $currentRank): bool
    {
        return $currentRank >= self::MaxRankFor($awardId, $kaMaxLevel);
    }

    /**
     * Order of the Zodiac is granted once per calendar month, so its twelve positions
     * are months rather than levels. It is the only award of that nature.
     *
     * A name for a fact several call sites need — not a taxonomy over a family that
     * does not exist. See 2026-08-27-zodiac-monthly-awards-design.md.
     */
    public static function IsMonthlyLadder(int $awardId): bool
    {
        return $awardId === 30;
    }

    /** @var list<string> 1-indexed in the accessors below. */
    private const MONTH_NAMES = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    /**
     * Single-letter month label for a Zodiac pill: J F M A M J J A S O N D.
     * Ambiguous on its own by design — the full name rides along in data-tip.
     */
    public static function MonthInitial(int $month): string
    {
        $name = self::MonthName($month);

        return $name === '' ? '' : substr($name, 0, 1);
    }

    public static function MonthName(int $month): string
    {
        return self::IsValidZodiacMonth($month) ? self::MONTH_NAMES[$month - 1] : '';
    }

    public static function IsValidZodiacMonth(int $month): bool
    {
        return $month >= 1 && $month <= 12;
    }

    /**
     * The month a grant date falls in — the reconciliation pre-fill. A suggestion the
     * officer confirms, never an automatic write: a monthly award is usually granted
     * at or just after the end of the month it honours.
     */
    public static function ZodiacMonthFromDate(string $date): int
    {
        if ($date === '' || strpos($date, '0000-00-00') === 0) {
            return 0;
        }
        $timestamp = strtotime($date);
        if ($timestamp === false) {
            return 0;
        }

        return (int) date('n', $timestamp);
    }

    /**
     * class_id => Paragon award_id (Class Levels / My Amtgard badge display).
     *
     * @return array<int, int>
     */
    public static function GetClassParagonMap(): array
    {
        return [
            1 => 37, 2 => 38, 3 => 39, 4 => 40, 5 => 41, 6 => 241, 7 => 42, 8 => 43,
            9 => 44, 10 => 45, 11 => 46, 12 => 47, 14 => 242, 15 => 49, 16 => 50, 17 => 51,
        ];
    }

    /**
     * Knighthood award_id => short name (milestones + belt detection).
     * Belt image URLs remain presentation-layer (template).
     *
     * @return array<int, string>
     */
    public static function GetKnightAwardMap(): array
    {
        return [
            17 => 'Flame',
            18 => 'Crown',
            19 => 'Serpent',
            20 => 'Sword',
            245 => 'Battle',
        ];
    }

    /**
     * Flatten MasterAwardIds from GetLadderMasterMap (includes Warlord 12).
     *
     * @return list<int>
     */
    public static function GetMasterAwardIds(): array
    {
        $ids = [];
        foreach (self::GetLadderMasterMap() as $info) {
            foreach ((array)($info['MasterAwardIds'] ?? []) as $masterId) {
                $masterId = (int)$masterId;
                if ($masterId > 0) {
                    $ids[$masterId] = true;
                }
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * Paragon award_ids (values of GetClassParagonMap).
     *
     * @return list<int>
     */
    public static function GetParagonAwardIds(): array
    {
        return array_values(array_unique(array_map('intval', array_values(self::GetClassParagonMap()))));
    }

    public function LookupAward($request)
    {
        if (valid_id($request['KingdomId']) && valid_id($request['AwardId'])) {
            $kingdomaward = new yapo($this->db, DB_PREFIX . 'kingdomaward');
            $kingdomaward->clear();
            $kingdomaward->kingdom_id = $request['KingdomId'];
            $kingdomaward->award_id = $request['AwardId'];
            if (!$kingdomaward->find()) {
                // No matching kingdomaward row — return an invalid id so callers
                // don't create an orphaned award grant against a stale id.
                return array(0, $request['AwardId']);
            }
            return array($kingdomaward->kingdomaward_id, $kingdomaward->award_id);
        }
    }

    public function LookupKingdomAward($request)
    {
        if (valid_id($request['KingdomAwardId'])) {
            $kingdomaward = new yapo($this->db, DB_PREFIX . 'kingdomaward');
            $kingdomaward->clear();
            $kingdomaward->kingdomaward_id = $request['KingdomAwardId'];
            $kingdomaward->find();
            return array($kingdomaward->kingdom_id, $kingdomaward->award_id);
        }
    }

    public function GetAwardList($request)
    {
        // This query reads ork_award alone -- there is no kingdomaward (ka) join here --
        // so "ladder" means the OFFICIAL ladder definition. Spelling it ka.is_ladder made
        // every IsLadder=Ladder/NonLadder call a SQL error. Ladder and title are separate
        // variables so passing both filters no longer clobbers one with the other.
        $ladder_clause = '';
        $title_clause  = '';
        if ($request['IsLadder'] == 'Ladder') {
            $ladder_clause = " and " . self::OfficialLadderSql('a');
        } elseif ($request['IsLadder'] == 'NonLadder') {
            $ladder_clause = " and not (" . self::OfficialLadderSql('a') . ")";
        }
        if ($request['IsTitle'] == 'Title') {
            $title_clause = " and a.is_title = 1";
        } elseif ($request['IsTitle'] == 'NonTitle') {
            $title_clause = " and a.is_title = 0";
        }
        if (isset($request['OfficerRole']) && $request['OfficerRole'] == 'Awards') {
            $officer_role_clause = " and officer_role = 'none'";
        } elseif (isset($request['OfficerRole']) && $request['OfficerRole'] == 'Officers') {
            $officer_role_clause = " and officer_role != 'none'";
        }
        $sql = "select award_id, name, a.award_id, a.is_ladder, is_title, title_class, a.officer_role, a.peerage
    				from " . DB_PREFIX . "award a 
    				where 1
    					$ladder_clause
    					$title_clause
            $officer_role_clause
    				order by is_ladder, a.is_title, a.title_class desc, a.name";
        $r = $this->db->query($sql);

        $response = array();
        $response['Awards'] = array();
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $response['Awards'][] = array(
                    'KingdomAwardId' => $r->award_id,
                    'KingdomAwardName' => $r->name,
                    'ReignLimit' => 0,
                    'MonthLimit' => 0,
                    'AwardName' => $r->name,
                    'AwardId' => $r->award_id,
                    'IsLadder' => $r->is_ladder,
                    'IsTitle' => $r->is_title,
                    'TitleClass' => $r->title_class,
                      'OfficerRole' => $r->officer_role,
                    'Peerage' => $r->peerage
                );
            }
            $response['Status'] = Success();
        } else {
            $response['Status'] = InvalidParameter(null, 'Problem processing your request.');
        }
        return $response;
    }

    /**
     * Awards a "Custom Title" may be aliased to: peerage-ladder rungs and other titles.
     * Drives the Add Award modal's "Alias of" dropdown on the player, kingdom, and park
     * profiles. The list is global (not kingdom-specific), so it is shared across all three.
     *
     * @return array ['Peerage' => [...], 'Titles' => [...]] of ['AwardId','Name','Peerage'] rows
     */
    public function fetch_custom_title_alias_options()
    {
        $sql = "SELECT award_id, name, peerage, is_title
    		FROM " . DB_PREFIX . "award
    		WHERE officer_role = 'none'
    		  AND name <> 'Custom Title'
    		  AND name <> 'Custom Award'
    		  AND (peerage IN ('Page','Lords-Page','Squire','Man-At-Arms','Master','Knight') OR is_title = 1)
    		ORDER BY FIELD(peerage,'Knight','Master','Squire','Man-At-Arms','Lords-Page','Page') DESC, is_title DESC, name ASC";
        $r = $this->db->query($sql);
        $peerage = [];
        $titles = [];
        if ($r !== false && $r->size() > 0) {
            while ($r->next()) {
                $row = [
                    'AwardId' => (int)$r->award_id,
                    'Name'    => $r->name,
                    'Peerage' => $r->peerage,
                ];
                if (in_array($r->peerage, ['Page','Lords-Page','Squire','Man-At-Arms','Master','Knight'], true)) {
                    $peerage[] = $row;
                } elseif ((int)$r->is_title === 1) {
                    $titles[] = $row;
                }
            }
        }
        return ['Peerage' => $peerage, 'Titles' => $titles];
    }

    public function CreateAward($request)
    {
        // This is the SHARED award catalog every kingdom reads -- not Kingdom::CreateAward,
        // which is a kingdom's own definitions and has always had kingdom.award.create.
        // Editing it affects the whole installation, hence a global permission.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'global.award_catalog.manage', 'global', 0, AUTH_CREATE)) {
            $this->log->Write('Award', $mundane_id, LOG_ADD, $request);
            $this->award->clear();
            $this->award->name = $request['Name'];
            // IsLadder is registered in JsonServer::ADDITIVE_OPTIONAL_PARAMETERS, so
            // wrangle_parameters() no longer rejects a call that omits it. Absence
            // means "leave alone" here too -- reading the key unconditionally warns
            // and hands yapo a null, which it silently drops. Same array_key_exists()
            // discipline Kingdom::CreateAward/EditAward use.
            if (array_key_exists('IsLadder', $request)) {
                $this->award->is_ladder = (int) $request['IsLadder'] === 1 ? 1 : 0;
            }
            $this->award->is_title = $request['IsTitle'];
            $this->award->title_class = $request['TitleClass'];
            $this->award->peerage = $request['Peerage'];
            $this->award->officer_role = $request['OfficerRole'];
            $this->award->save();
        } else {
            return NoAuthorization();
        }
    }

    public function EditAward($request)
    {
        // See CreateAward: the shared catalog, not a kingdom's own awards.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'global.award_catalog.manage', 'global', 0, AUTH_EDIT)) {
            $this->log->Write('Award', $mundane_id, LOG_EDIT, $request);
            $this->award->clear();
            $this->award->award_id = $request['AwardId'];
            if ($this->award->find()) {
                $this->award->name = $request['Name'];
                // Absence means "leave alone" -- see CreateAward's note.
                if (array_key_exists('IsLadder', $request)) {
                    $this->award->is_ladder = (int) $request['IsLadder'] === 1 ? 1 : 0;
                }
                $this->award->is_title = $request['IsTitle'];
                $this->award->title_class = $request['TitleClass'];
                $this->award->peerage = $request['Peerage'];
                $this->award->officer_role = $request['OfficerRole'];
                $this->award->save();

            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveAward($request)
    {
        // See CreateAward: the shared catalog, not a kingdom's own awards.
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorizationgate->checkPermissionOrAuthority($mundane_id, 'global.award_catalog.manage', 'global', 0, AUTH_EDIT)) {
            $this->log->Write('Award', $mundane_id, LOG_REMOVE, $request);
            $this->award->award_id = $request['AwardId'];
            if ($this->award->find()) {
                $this->award->delete();
            }
            return Success();
        }
        return NoAuthorization();
    }

    public function create_system_awards()
    {

        $this->create_award('Master Rose', 0, 1, 10, 'Master');
        $this->create_award('Master Smith', 0, 1, 10, 'Master');
        $this->create_award('Master Lion', 0, 1, 10, 'Master');
        $this->create_award('Master Owl', 0, 1, 10, 'Master');
        $this->create_award('Master Dragon', 0, 1, 10, 'Master');
        $this->create_award('Master Garber', 0, 1, 10, 'Master');
        $this->create_award('Master Jovius', 0, 1, 10);
        $this->create_award('Master Zodiac', 0, 1, 10);
        $this->create_award('Master Mask', 0, 1, 10);
        $this->create_award('Master Hydra', 0, 1, 10);
        $this->create_award('Master Griffin', 0, 1, 10);
        $this->create_award('Warlord', 0, 1, 10, 'Master');

        $this->create_award("Lord's Page", 0, 1, 5, 'Lords-Page');
        $this->create_award('Man-at-Arms', 0, 1, 5, 'Man-at-Arms');
        $this->create_award('Page', 0, 1, 5, 'Page');
        $this->create_award('Squire', 0, 1, 15, 'Squire');

        $this->create_award('Knight of the Flame', 0, 1, 20, 'Knight');
        $this->create_award('Knight of the Crown', 0, 1, 20, 'Knight');
        $this->create_award('Knight of the Serpent', 0, 1, 20, 'Knight');
        $this->create_award('Knight of the Sword', 0, 1, 20, 'Knight');

        $this->create_award('Order of the Rose', 1, 0, 0);
        $this->create_award('Order of the Smith', 1, 0, 0);
        $this->create_award('Order of the Lion', 1, 0, 0);
        $this->create_award('Order of the Owl', 1, 0, 0);
        $this->create_award('Order of the Dragon', 1, 0, 0);
        $this->create_award('Order of the Garber', 1, 0, 0);
        $this->create_award('Order of the Warrior', 1, 0, 0);
        $this->create_award('Order of the Jovius', 1, 0, 0);
        $this->create_award('Order of the Mask', 1, 0, 0);
        $this->create_award('Order of the Zodiac', 1, 0, 0);
        $this->create_award('Order of the Walker in the Middle', 1, 0, 0);
        $this->create_award('Order of the Hydra', 1, 0, 0);
        $this->create_award('Order of the Griffin', 1, 0, 0);
        $this->create_award('Order of the Flame', 1, 0, 0);

        $this->create_award('Defender', 0, 1, 10);
        $this->create_award('Weaponmaster', 0, 1, 10);

        $this->create_award('Master Anti-Paladin', 0, 1, 10);
        $this->create_award('Master Archer', 0, 1, 10);
        $this->create_award('Master Assassin', 0, 1, 10);
        $this->create_award('Master Barbarian', 0, 1, 10);
        $this->create_award('Master Bard', 0, 1, 10);
        $this->create_award('Master Druid', 0, 1, 10);
        $this->create_award('Master Healer', 0, 1, 10);
        $this->create_award('Master Monk', 0, 1, 10);
        $this->create_award('Master Monster', 0, 1, 10);
        $this->create_award('Master Paladin', 0, 1, 10);
        $this->create_award('Master Peasant', 0, 1, 10);
        $this->create_award('Master Raider', 0, 1, 10);
        $this->create_award('Master Scout', 0, 1, 10);
        $this->create_award('Master Warrior', 0, 1, 10);
        $this->create_award('Master Wizard', 0, 1, 10);

        $this->create_award('Lord', 0, 1, 30);
        $this->create_award('Lady', 0, 1, 30);
        $this->create_award('Baronet', 0, 1, 40);
        $this->create_award('Baronetess', 0, 1, 40);
        $this->create_award('Baron', 0, 1, 50);
        $this->create_award('Baroness', 0, 1, 50);
        $this->create_award('Viscount', 0, 1, 60);
        $this->create_award('Viscountess', 0, 1, 60);
        $this->create_award('Count', 0, 1, 70);
        $this->create_award('Countess', 0, 1, 70);
        $this->create_award('Marquis', 0, 1, 80);
        $this->create_award('Marquess', 0, 1, 80);
        $this->create_award('Duke', 0, 1, 90);
        $this->create_award('Duchess', 0, 1, 90);
        $this->create_award('Archduke', 0, 1, 100);
        $this->create_award('Archduchess', 0, 1, 100);
        $this->create_award('Grand Duke', 0, 1, 110);
        $this->create_award('Grand Duchess', 0, 1, 110);

        $this->create_award('Sheriff', 0, 0, 0);
        $this->create_award('Provincial Baron', 0, 0, 0);
        $this->create_award('Provincial Baroness', 0, 0, 0);
        $this->create_award('Provincial Duke', 0, 0, 0);
        $this->create_award('Provincial Duchess', 0, 0, 0);
        $this->create_award('Provincial Grand Duke', 0, 0, 0);
        $this->create_award('Provincial Grand Duchess', 0, 0, 0);

        $this->create_award('Shire Regent', 0, 0, 0);
        $this->create_award('Baronial Regent', 0, 0, 0);
        $this->create_award('Ducal Regent', 0, 0, 0);
        $this->create_award('Grand Ducal Regent', 0, 0, 0);

        $this->create_award('Shire Clerk', 0, 0, 0);
        $this->create_award('Baronial Seneschal', 0, 0, 0);
        $this->create_award('Ducal Chancellor', 0, 0, 0);
        $this->create_award('Grand Ducal General Minister', 0, 0, 0);

        $this->create_award('Provincial Champion', 0, 0, 0);
        $this->create_award('Baronial Champion', 0, 0, 0);
        $this->create_award('Ducal Defender', 0, 0, 0);
        $this->create_award('Grand Ducal Defender', 0, 0, 0);

        $this->create_award('Kingdom Champion', 0, 0, 0);
        $this->create_award('Kingdom Regent', 0, 0, 0);
        $this->create_award('Kingdom Prime Minister', 0, 0, 0);
        $this->create_award('Kingdom Monarch', 0, 0, 0);

        $this->create_award('Director of the Board', 0, 0, 0);

        $this->create_award('Custom Award', 0, 0, 0);
    }

    public function create_award($name, $is_ladder, $is_title, $title_class, $peerage = 'None', $officer_role = 'none')
    {
        $this->award->clear();
        $this->award->name = $name;
        $this->award->is_ladder = $is_ladder;
        $this->award->is_title = $is_title;
        $this->award->title_class = $title_class;
        $this->award->peerage = $peerage;
        $this->award->officer_role = $officer_role;
        $this->award->save();
    }

    /**
     * Which section of an award dropdown one catalog row belongs in.
     *
     * The buckets themselves are a UI concern, but the RULE is not: it reads
     * is_ladder / peerage / is_title / title_class off a GetAwardList()-shaped row,
     * and two surfaces now need the same answer — the grant/recommend pickers (via
     * GetAwardOptionGroups() below) and the Scrollery composer, whose own printable
     * list is filtered by Scroll::OrderForAwardRow() long before it gets here.
     * Restating the ladder in the second caller would be a second opinion that can
     * drift, so both read this.
     *
     * Returns 'Custom' for the two custom entries, which every caller renders
     * OUTSIDE the groups (they are standalone options, not a section).
     *
     * @param array<string, mixed> $award  A GetAwardList() row.
     * @param list<int>            $pseudoLadderIds  pseudoLadderKingdomAwardIds().
     */
    public static function OptionGroupLabelFor(array $award, array $pseudoLadderIds): string
    {
        $sysName = $award['AwardName'] ?? $award['KingdomAwardName'] ?? '';

        // KaIsLadder is ork_kingdomaward.is_ladder. It is tested before the Custom
        // names because a kingdom ladder may be built on the Custom Award placeholder.
        if (!empty($award['KaIsLadder'])
            || in_array((int) ($award['KingdomAwardId'] ?? 0), $pseudoLadderIds, true)) {
            return self::LADDER_GROUP;
        }
        if ($sysName === 'Custom Award' || $sysName === 'Custom Title') {
            return 'Custom';
        }
        if (!empty($award['IsLadder'])) {
            return self::LADDER_GROUP;
        }
        if (in_array($sysName, ['Defender', 'Master'], true)) {
            return 'Noble Titles';
        }
        if ($sysName === 'Weaponmaster') {
            return 'Other';
        }
        if (($award['Peerage'] ?? '') === 'Knight') {
            return 'Knighthoods';
        }
        if (($award['Peerage'] ?? '') === 'Paragon') {
            return 'Paragons';
        }
        if (($award['Peerage'] ?? '') === 'Master'
            || (!empty($award['IsTitle']) && ($award['TitleClass'] ?? 0) == 10)) {
            return 'Masterhoods';
        }
        if (in_array($award['Peerage'] ?? '', ['Squire', 'Man-At-Arms', 'Page', 'Lords-Page'], true)
            || $sysName === 'Apprentice') {
            return 'Associate Titles';
        }
        if ((!empty($award['IsTitle']) && ($award['TitleClass'] ?? 0) >= 30)
            || $sysName === 'Esquire') {
            return 'Noble Titles';
        }

        return 'Other';
    }

    /**
     * The section order every award dropdown renders in. 'Custom' is deliberately
     * absent: those entries are standalone options below the groups.
     *
     * @return list<string>
     */
    public static function OptionGroupOrder(): array
    {
        return [
            self::LADDER_GROUP,
            'Knighthoods',
            'Masterhoods',
            'Paragons',
            'Noble Titles',
            'Associate Titles',
            'Other',
        ];
    }

    /**
     * Structured award dropdown groups for UI rendering (T-AWD-01).
     *
     * @return array<string, mixed>
     */
    public function GetAwardOptionGroups($request)
    {
        $kingdomId = valid_id($request['KingdomId'] ?? 0) ? (int) $request['KingdomId'] : 0;
        $officerRole = $request['OfficerRole'] ?? null;

        if ($kingdomId > 0) {
            $kingdom = new Kingdom();
            $awards = $kingdom->GetAwardList([
                'IsLadder' => null,
                'IsTitle' => null,
                'KingdomId' => $kingdomId,
                'OfficerRole' => $officerRole,
            ]);
        } else {
            $awards = $this->GetAwardList([
                'IsLadder' => null,
                'IsTitle' => null,
                'OfficerRole' => $officerRole,
            ]);
        }

        if (($awards['Status']['Status'] ?? 1) != 0) {
            return ['Status' => $awards['Status'], 'Groups' => [], 'StandaloneOptions' => []];
        }

        $items = $awards['Awards'] ?? [];
        usort($items, static function (array $a, array $b): int {
            return strcmp($a['KingdomAwardName'] ?? '', $b['KingdomAwardName'] ?? '');
        });

        $pseudoLadderIds = self::pseudoLadderKingdomAwardIds();

        $buckets = ['Custom' => []];
        foreach (self::OptionGroupOrder() as $label) {
            $buckets[$label] = [];
        }
        foreach ($items as $award) {
            $label = self::OptionGroupLabelFor($award, $pseudoLadderIds);
            if ($label === self::LADDER_GROUP) {
                // OptionGroupLabelFor() says WHAT an award is; the picker also says whose
                // ladder it is. OfficialIsLadder (one of the 16 Amtgard orders) wins ties:
                // a kingdom can never lower an official ladder. The system-award list
                // (kingdomId == 0) has no kingdom row, so its IsLadder doubles as official.
                $label = !empty($award['OfficialIsLadder'] ?? $award['IsLadder'] ?? 0)
                    ? 'Official Ladder Awards'
                    : 'Kingdom Ladder Awards';
            }
            $buckets[$label][] = $award;
        }

        $groups = [];
        foreach (self::OptionGroupOrder() as $label) {
            // Official and kingdom ladders must be visibly distinguishable in every
            // picker, so the one ladder section renders as two groups.
            $sections = $label === self::LADDER_GROUP
                ? ['Official Ladder Awards', 'Kingdom Ladder Awards']
                : [$label];
            foreach ($sections as $section) {
                if (($buckets[$section] ?? []) !== []) {
                    $groups[] = ['Label' => $section, 'Items' => $buckets[$section]];
                }
            }
        }

        return [
            'Status' => Success(),
            'Groups' => $groups,
            'StandaloneOptions' => $buckets['Custom'],
            'PseudoLadderIds' => $pseudoLadderIds,
        ];
    }

    /**
     * GhettoCache "call" name for the rendered <option> list.
     *
     * Named once so the writer (GetAwardOptionListHtml) and the invalidator
     * (BustAwardOptionListCache) can never drift apart -- a bust that misses by
     * one character is indistinguishable from no bust at all.
     */
    public const OPTION_LIST_CACHE_CALL = 'Award.GetAwardOptionListHtml';

    /**
     * Version 1: data-max-rank attribute added to <option> elements (2026-08-27).
     * Bump this when the emitted <option> markup changes.
     *
     * A version bump only invalidates at DEPLOY. It does nothing for a monarch
     * who toggles a ladder flag at runtime -- that is what the bust below is for.
     */
    private const OPTION_LIST_CACHE_VERSION = 1;

    /**
     * Every OfficerRole this list is ever cached under.
     *
     * Kept exhaustive on purpose: bust() can only delete keys it can name, so a
     * new fetch_award_option_list() call site with a third role would silently
     * keep serving a stale list. The two live values come from every caller of
     * Model_Award::fetch_award_option_list(); null covers the method's own
     * default should anything call it bare.
     *
     * @var list<string|null>
     */
    private const OPTION_LIST_OFFICER_ROLES = ['Awards', 'Officers', null];

    /**
     * @param string|null $officerRole
     */
    private static function OptionListCacheKey(int $kingdomId, $officerRole): string
    {
        return Ork3::$Lib->ghettocache->key([
            'KingdomId' => $kingdomId,
            'OfficerRole' => $officerRole,
            'v' => self::OPTION_LIST_CACHE_VERSION,
        ]);
    }

    /**
     * Drop one kingdom's cached award <option> markup.
     *
     * WHY THIS EXISTS: the rendered markup carries data-is-ladder / data-max-rank,
     * and the Add Award pill builder returns early when data-is-ladder is absent —
     * it renders no rank control at all. Before ladders, a stale option list was
     * cosmetic (an old award name for up to 20 minutes). Now that
     * Player::RejectUnrankedLadderGrant() refuses a rankless ladder grant, a stale
     * entry is a DEAD END: the officer is told to "choose a rank" by a page that
     * never drew the rank control, and the award stays ungrantable until the TTL
     * expires. So the moment a kingdom's ladder configuration changes, the markup
     * describing it has to go.
     *
     * @param int $kingdomId
     * @return void
     */
    public static function BustAwardOptionListCache($kingdomId)
    {
        $kingdomId = (int) $kingdomId;
        if ($kingdomId <= 0) {
            return;
        }
        foreach (self::OPTION_LIST_OFFICER_ROLES as $role) {
            Ork3::$Lib->ghettocache->bust(
                self::OPTION_LIST_CACHE_CALL,
                self::OptionListCacheKey($kingdomId, $role)
            );
        }
    }

    public function GetAwardOptionListHtml(int $kingdomId = 0, $officerRole = null)
    {
        $cacheKey = self::OptionListCacheKey((int) $kingdomId, $officerRole);
        if (($cached = Ork3::$Lib->ghettocache->get(self::OPTION_LIST_CACHE_CALL, $cacheKey, 1200)) !== false) {
            return $cached;
        }

        $grouped = $this->GetAwardOptionGroups([
            'KingdomId' => (int) $kingdomId,
            'OfficerRole' => $officerRole,
        ]);
        if (($grouped['Status']['Status'] ?? 1) != 0) {
            return false;
        }

        $options = '';

        foreach ($grouped['Groups'] ?? [] as $group) {
            $label = $group['Label'] ?? '';
            $items = $group['Items'] ?? [];
            if ($items === []) {
                continue;
            }
            $options .= "<optgroup label='" . htmlspecialchars($label, ENT_QUOTES) . "'>";
            foreach ($items as $award) {
                $extra = '';
                if ($label === 'Kingdom Ladder Awards') {
                    // No official award backs this rung -- data-award-id stays 0.
                    $extra = " data-is-ladder='1' data-award-id='0'";
                } elseif ($label === 'Official Ladder Awards') {
                    $extra = " data-is-ladder='1' data-award-id='" . htmlspecialchars((int) ($award['AwardId'] ?? 0), ENT_QUOTES) . "'";
                } elseif ($label === 'Masterhoods') {
                    $extra = " data-award-id='" . htmlspecialchars((int) ($award['AwardId'] ?? 0), ENT_QUOTES) . "' data-peerage='Master'";
                }
                // The client must never guess a ladder's height from the award NAME
                // (see Award::MaxRankFor) -- every option carries the real answer.
                $maxRank = self::MaxRankFor((int) ($award['AwardId'] ?? 0), (int) ($award['MaxLevel'] ?? 0));
                $extra .= " data-max-rank='" . $maxRank . "'";
                $options .= "<option value='" . htmlspecialchars($award['KingdomAwardId'], ENT_QUOTES) . "'{$extra}>" . htmlspecialchars($award['KingdomAwardName'], ENT_QUOTES) . "</option>";
            }
            $options .= "</optgroup>";
        }

        foreach ($grouped['StandaloneOptions'] ?? [] as $award) {
            $sysName = $award['AwardName'] ?? $award['KingdomAwardName'];
            $kaName = $award['KingdomAwardName'] ?? $sysName;
            $dataAttrs = '';
            if ($sysName === 'Custom Title' && $kaName === 'Custom Title') {
                $dataAttrs = " data-custom-title='1' data-award-id='" . htmlspecialchars($award['AwardId'], ENT_QUOTES) . "'";
            } elseif ($sysName === 'Custom Award' && $kaName === 'Custom Award') {
                $dataAttrs = " data-custom-award='1' data-award-id='" . htmlspecialchars($award['AwardId'], ENT_QUOTES) . "'";
            }
            $dataAttrs .= " data-max-rank='" . self::MaxRankFor((int) ($award['AwardId'] ?? 0), (int) ($award['MaxLevel'] ?? 0)) . "'";
            $options .= "<option value='" . htmlspecialchars($award['KingdomAwardId'], ENT_QUOTES) . "'" . $dataAttrs . ">" . htmlspecialchars($kaName, ENT_QUOTES) . "</option>";
        }

        return Ork3::$Lib->ghettocache->cache(self::OPTION_LIST_CACHE_CALL, $cacheKey, $options);
    }

    /**
     * Legacy hardcoded list of kingdom-original ladder awards (kingdomaward_ids
     * with no backing official ork_award ladder row).
     *
     * NOT the source of truth on this branch. Kingdom ladders are read from
     * ork_kingdomaward.is_ladder -- see LadderSql() / OfficialLadderSql() above,
     * GetAwardOptionGroups() and Report::GetLadderAwardGrid() -- so a kingdom
     * that invents (or re-creates) a ladder award flags the row instead of
     * editing this list.
     *
     * The list is kept, unchanged from upstream, only so the upstream call sites
     * that still consult it keep working until they are moved onto the column:
     * the Court Planner (Controller_Court, Court_detail.tpl), Model_Award::
     * fetch_award_option_groups(), and the IsPseudoLadder flag on
     * Player::AwardsForPlayer(). Every id here is expected to carry
     * is_ladder = 1 in ork_kingdomaward as well; an id that is listed but not
     * flagged (check 7513 after a data reload) is a ladder to those call sites
     * and a plain award everywhere else.
     *
     * @return list<int>
     */
    public static function pseudoLadderKingdomAwardIds(): array
    {
        return [
            7067, 7249, 6628, 5813, 6045, 6050, 6430, 6283, 7055,
            6403, 6297, 7273, 7070, 6311, 6310, 7277, 6411, 6771,
            6577, 94, 7084, 6171, 6574, 7254,
            7513, // Hunter (The Painted Skies) -- added 2026-10-04
            7531, // Order of the Marksman (13 Roads) -- added 2026-11-05
        ];
    }

    /**
     * Award names, lower-cased, that a GetAwardList()-shaped row set says are
     * officer positions — i.e. carry a resolved (non-null, non-'none') OfficerRole.
     * A row with no OfficerRole key at all is skipped rather than treated as
     * evidence either way: this is describing what the catalog actually resolved,
     * not guessing about a malformed row.
     *
     * Underscored, like the rest of this dangling-officer group: Award is on the
     * JSON service whitelist, and none of these take a token.
     *
     * @param array<int, array<string, mixed>> $awards
     * @return array<string, true>
     */
    public static function officer_names_from(array $awards): array
    {
        $names = [];
        foreach ($awards as $row) {
            if (!array_key_exists('OfficerRole', $row)) {
                continue;
            }

            $role = strtolower(trim((string) ($row['OfficerRole'] ?? '')));
            if ($role === '' || $role === 'none') {
                continue;
            }

            $name = strtolower(trim((string) ($row['KingdomAwardName'] ?? $row['kingdom_awardname'] ?? '')));
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * Whether a DANGLING award/kingdomaward row — its own award_id join missed,
     * so both AwardId and OfficerRole come back NULL (archery's real grants have
     * this shape on purpose, under base award_id 0/94/131) — is actually an
     * officer position wearing archery's cover, rather than a genuine archery
     * grant or an uncovered ladder/title.
     *
     * Two signals, either sufficient:
     * - A RESOLVED SIBLING of the exact same name in $officerNames (built by
     *   officer_names_from() from the same catalog) — catches a position
     *   whose own base award went missing while a working copy of the same name
     *   still resolves elsewhere in the SAME kingdom. Kingdom 28's second
     *   "Sheriff": kingdomaward_id 5028 points at award_id 163 (no ork_award row);
     *   sibling kingdomaward_id 4935 resolves to award_id 70, officer_role='park'.
     * - Kingdom::awardNameLooksLikeOfficer()'s body-prefix + role-suffix pattern —
     *   catches a position with NO sibling anywhere in its own kingdom at all.
     *   Kingdom 21's "Shire Champion" (kingdomaward_id 6437, award_id 0) is the
     *   ONLY "Shire Champion" row that kingdom has — no in-kingdom sibling exists
     *   to check — but every OTHER kingdom spelling the same position (award_id
     *   206, officer_role='principality') resolves fine, and the name matches the
     *   pattern unambiguously.
     *
     * Neither signal alone covers both real cases: the pattern alone was already
     * rejected for GetAwardList()'s own Awards/Officers bucketing (it misses bare
     * "Sheriff" and bare "Defender"), and the sibling search alone misses a
     * position with no surviving in-kingdom spelling at all. Combined, they cover
     * every dangling officer position found in the real data across kingdoms 21
     * and 28, while still leaving Warlord, Defender and every archery name open —
     * none of those match the pattern, and none have an officer sibling.
     *
     * @param array<string, true> $officerNames
     */
    public static function is_dangling_row_an_officer(string $name, array $officerNames): bool
    {
        $key = strtolower(trim($name));
        if ($key === '') {
            return false;
        }

        return isset($officerNames[$key]) || Kingdom::awardNameLooksLikeOfficer($name);
    }

    /**
     * Officer-position names known for one kingdom's own catalog — see
     * is_dangling_row_an_officer() for how a dangling row is actually judged
     * against this map. Cached per request: a player's award history, a bulk run,
     * or the create dropdown touches at most a handful of distinct kingdoms.
     *
     * @return array<string, true>
     */
    public static function officer_names_for_kingdom(int $kingdomId): array
    {
        static $cache = [];
        if ($kingdomId <= 0) {
            return [];
        }

        if (!array_key_exists($kingdomId, $cache)) {
            $response          = Ork3::$Lib->kingdom->GetAwardList([
                'IsLadder'  => 'Both',
                'IsTitle'   => 'Both',
                'KingdomId' => $kingdomId,
            ]);
            $cache[$kingdomId] = self::officer_names_from($response['Awards'] ?? []);
        }

        return $cache[$kingdomId];
    }

    /**
     * The catalog a granted award's kingdomaward belongs to, from an
     * AwardsForPlayer()-shaped row (ParkId/KingdomId/KingdomAwardName). A
     * park-granted award (ParkId set) uses its park's own kingdom, not
     * at_kingdom_id — most park grants do carry it, but ~1,600 leave it blank, and
     * the park's own kingdom is the authoritative catalogue either way.
     */
    public static function kingdom_for_grant_row(array $row): int
    {
        $parkId = (int) ($row['ParkId'] ?? 0);
        if ($parkId > 0) {
            static $parkCache = [];
            if (!array_key_exists($parkId, $parkCache)) {
                $parkCache[$parkId] = Ork3::$Lib->park->GetParkDetails(['ParkId' => $parkId]);
            }
            $park = is_array($parkCache[$parkId]) ? $parkCache[$parkId] : [];

            return (int) ($park['KingdomId'] ?? 0);
        }

        return (int) ($row['KingdomId'] ?? 0);
    }

    /**
     * Corrects one AwardsForPlayer()-shaped row's OfficerRole for the dangling
     * shape is_dangling_row_an_officer() closes — see that method's docblock. A
     * resolved AwardId is left untouched: AwardsForPlayer()'s own
     * COALESCE(alias.officer_role, a.officer_role) already gave it a real answer.
     */
    public static function correct_dangling_officer_role(array $row): array
    {
        if (($row['AwardId'] ?? null) !== null) {
            return $row;
        }

        $name = (string) ($row['KingdomAwardName'] ?? '');
        if (self::is_dangling_row_an_officer($name, self::officer_names_for_kingdom(self::kingdom_for_grant_row($row)))) {
            $row['OfficerRole'] = 'other-officer';
        }

        return $row;
    }

    /**
     * THE answer to "is this kingdomaward a ladder?", for PHP callers.
     *
     * Three cases, any one of which is sufficient:
     *   1. the kingdom's own row says so (ork_kingdomaward.is_ladder)
     *   2. the base catalog row says so (ork_award.is_ladder)
     *   3. it is a kingdom-original ladder, which has no catalog row at all and
     *      so can only be recognised by pseudoLadderKingdomAwardIds()
     *
     * GREATEST/"either side says so", not COALESCE: both is_ladder columns are
     * `NOT NULL DEFAULT 0`, so COALESCE never falls through to the catalog.
     *
     * Callers previously each guessed instead, and the most common guess was
     * `Rank > 0` -- "it has a rank, so it must be a ladder". That is circular:
     * a ladder recommendation saved before its award was recognised has no rank,
     * so it reads as non-ladder, so the UI hides the rank picker, so the rank can
     * never be added. Use this, never the rank.
     */
    public static function effectiveIsLadder($kingdomaward_id, $kaIsLadder = 0, $awardIsLadder = 0): bool
    {
        if ((int) $kaIsLadder === 1 || (int) $awardIsLadder === 1) {
            return true;
        }
        return in_array((int) $kingdomaward_id, self::pseudoLadderKingdomAwardIds(), true);
    }

    /**
     * Kingdom-original ladders grouped by the SAME slug rule the State of Amtgard
     * grid uses: the name with a leading "Order of the" stripped. Returns
     * kingdomaward_id => ['Slug', 'Name', 'Kingdom'].
     *
     * Why this exists: held ranks are keyed "k<kingdomaward_id>" for these awards
     * (Player::GetAwardMaxRanks), so a principality's own row of a ladder is a
     * different bucket from its parent kingdom's row -- Painted Skies' "Hunter" and
     * Northern Lights' "Order of the Hunter" do not see each other. The grid
     * deliberately merges them ("a principality that splits off keeps running the
     * parent's ladder"), so the two disagree.
     *
     * This is NOT used to merge the buckets. Measured on production: only 2 of the
     * 5 multi-kingdom slug groups are parent/child, and only 9 players are affected,
     * so merging would change suggested ranks far more widely than the problem
     * warrants. It is used to TELL the officer what the recipient holds elsewhere
     * and let them decide. The one place they ARE merged is a recommendation's
     * "already has" test -- see pseudoLadderEquivalenceGroups().
     *
     * @return array<int, array{Slug: string, Name: string, Kingdom: string}>
     */
    public function pseudoLadderSiblings(): array
    {
        $ids = array_map('intval', self::pseudoLadderKingdomAwardIds());
        if (!$ids) {
            return [];
        }
        $out = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.name, k.name AS kingdom_name
               FROM ' . DB_PREFIX . 'kingdomaward ka
               LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = ka.kingdom_id
              WHERE ka.kingdomaward_id IN (' . implode(',', $ids) . ')'
        );
        if (!$rs) {
            return [];
        }
        while ($rs->Next()) {
            $name = (string) $rs->name;
            // Same expression as Report::StateOfAmtgard's pseudoGroups.
            $out[(int) $rs->kingdomaward_id] = [
                'Slug'    => strtolower(trim(preg_replace('/^Order of (?:the )?/i', '', $name))),
                'Name'    => $name,
                'Kingdom' => (string) ($rs->kingdom_name ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Kingdom-original ladders that are one award under another kingdom's name.
     * The Amtgard Rules do not stratify the archery ladder yet, so kingdoms run it
     * as Hunter, Marksman, Sharpshooter or Archer. Keyed by pseudoLadderSiblings slug.
     */
    private const PSEUDO_LADDER_SLUG_ALIASES = [
        'marksman'     => 'hunter',
        'sharpshooter' => 'hunter',
        'archer'       => 'hunter',
    ];

    /**
     * Kingdom-original Masters (kingdomaward_id => ladder slug) that cover every
     * kingdom's row of their ladder, as GetLadderMasterMap's peerages cover theirs.
     */
    private const PSEUDO_LADDER_MASTERS = [
        7250 => 'hunter', // Master Hunter (Crystal Groves)
    ];

    private static $sharedAwardIds = null;

    /**
     * Kingdom-original ladders that are the same award across kingdoms: the same
     * slug (Desert Winds' and Crimson Sands' Roach), or slugs aliased together
     * (every kingdom's archery ladder). Holding any member at rank N is holding
     * the award at rank N, and holding the group's Master covers it.
     *
     * Their award_id is 0 or Custom Award, shared with unrelated awards, so the
     * kingdomaward_ids are the only thing that can tie them together. Groups of one
     * kingdomaward with no Master are left out: a caller's own kingdomaward_id
     * match already covers those.
     *
     * @return list<array{KaIds: list<int>, MasterKaIds: list<int>}>
     */
    public function pseudoLadderEquivalenceGroups(): array
    {
        $bySlug = [];
        foreach ($this->pseudoLadderSiblings() as $kaId => $sibling) {
            $slug = self::PSEUDO_LADDER_SLUG_ALIASES[$sibling['Slug']] ?? $sibling['Slug'];
            $bySlug[$slug]['KaIds'][] = (int) $kaId;
        }
        foreach (self::PSEUDO_LADDER_MASTERS as $kaId => $slug) {
            if (isset($bySlug[$slug])) {
                $bySlug[$slug]['MasterKaIds'][] = (int) $kaId;
            }
        }
        $groups = [];
        foreach ($bySlug as $group) {
            $group += ['MasterKaIds' => []];
            if (count($group['KaIds']) > 1 || $group['MasterKaIds']) {
                $groups[] = $group;
            }
        }
        return $groups;
    }

    /**
     * SQL predicate: held award row `$held` is the recommendation's kingdom-original
     * ladder (kingdomaward alias `$ka`) under any kingdom's name, at rank
     * `$minRank` or above, or that ladder's Master. With $minRank null it matches
     * ladder rows at any rank and leaves Masters out, for highest-rank lookups.
     * '0' when there are no groups.
     */
    public function sqlPseudoLadderEquivalentHeld(string $held, string $ka, ?string $minRank = null): string
    {
        $parts = [];
        foreach ($this->pseudoLadderEquivalenceGroups() as $group) {
            $members = implode(',', $group['KaIds']);
            $match = $held . '.kingdomaward_id IN (' . $members . ')'
                . ($minRank !== null ? ' AND ' . $held . '.rank >= ' . $minRank : '');
            if ($minRank !== null && $group['MasterKaIds']) {
                $match = '(' . $match . ') OR ' . $held . '.kingdomaward_id IN (' . implode(',', $group['MasterKaIds']) . ')';
            }
            $parts[] = '(' . $ka . '.kingdomaward_id IN (' . $members . ') AND (' . $match . '))';
        }
        return $parts ? '(' . implode(' OR ', $parts) . ')' : '0';
    }

    /**
     * award_ids that many unrelated kingdom awards share: 0 (a kingdom-original
     * award with no catalog row), Custom Award and Custom Title. Two award rows
     * agreeing on one of these are not thereby the same award, so an award_id
     * match must skip them.
     *
     * @return list<int>
     */
    public function sharedAwardIds(): array
    {
        if (self::$sharedAwardIds !== null) {
            return self::$sharedAwardIds;
        }
        $ids = [0];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT award_id FROM " . DB_PREFIX . "award WHERE name IN ('Custom Award', 'Custom Title')"
        );
        if ($rs) {
            while ($rs->Next()) {
                $ids[] = (int) $rs->award_id;
            }
        }
        return self::$sharedAwardIds = $ids;
    }

    /**
     * The same three cases as a SQL fragment, for queries that must filter or
     * select on it. Expects the kingdomaward and award table aliases.
     */
    public static function sqlEffectiveIsLadder(string $ka = 'ka', string $a = 'a'): string
    {
        $ids = array_map('intval', self::pseudoLadderKingdomAwardIds());
        $pseudo = $ids
            ? ', CASE WHEN ' . $ka . '.kingdomaward_id IN (' . implode(',', $ids) . ') THEN 1 ELSE 0 END'
            : '';
        return 'GREATEST(COALESCE(' . $ka . '.is_ladder, 0), COALESCE(' . $a . '.is_ladder, 0)' . $pseudo . ')';
    }

    /**
     * Read-through cache for a shaped award-option list (the Court Planner pickers).
     * The caller names the entry and gives the request it varies by; a miss is false.
     * Pairs with cacheOptionGroups(): GhettoCache arms the write's lifetime on the read.
     */
    public function cachedOptionGroups(string $call, array $request, int $ttl)
    {
        return Ork3::$Lib->ghettocache->get($call, Ork3::$Lib->ghettocache->key($request), $ttl);
    }

    public function cacheOptionGroups(string $call, array $request, $groups)
    {
        return Ork3::$Lib->ghettocache->cache($call, Ork3::$Lib->ghettocache->key($request), $groups);
    }
}

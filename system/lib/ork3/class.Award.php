<?php

class Award extends Ork3
{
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

    /**
     * Canonical, display-ordered list of protégé/association peerage ranks
     * surfaced in the player-profile "My Peers" / "My Associates" cards and the
     * award modals. Single source of truth: consumed by Player::GetBeltlineForPlayer()
     * and Award::OptionGroupLabelFor().
     *
     * Companion helpers: ProtegePeerageLabels() (display text), sqlProtegePredicate()/
     * sqlProtegePeerage()/sqlProtegeOrder() (shared SQL), and the self-service sponsor
     * matrix (BeltlineSponsorMatrix() and friends).
     *
     * NOTE: Report::BeltlineData splits this list by line: the Knight Beltline
     * Explorer uses the classic ranks only; the Paragon Beltline Explorer uses 'Apprentice'.
     *
     * @return list<string>
     */
    public static function ProtegePeerages(): array
    {
        return ['Squire', 'Man-At-Arms', 'Lords-Page', 'Page', 'Apprentice'];
    }

    /** @return array<string, array{one: string, many: string, to: string}> keyed by ProtegePeerages() order */
    public static function ProtegePeerageLabels(): array
    {
        return [
            'Squire'      => ['one' => 'Squire',         'many' => 'Squires',        'to' => 'Squire to'],
            'Man-At-Arms' => ['one' => 'Person-at-Arms', 'many' => 'People-at-Arms', 'to' => 'Person-at-Arms to'],
            'Lords-Page'  => ['one' => "Lord's Page",    'many' => 'Lords-Pages',    'to' => "Lord's Page to"],
            'Page'        => ['one' => 'Page',           'many' => 'Pages',          'to' => 'Page to'],
            'Apprentice'  => ['one' => 'Apprentice',     'many' => 'Apprentices',    'to' => 'Apprentice to'],
        ];
    }

    /**
     * null = full ProtegePeerages(); otherwise the intersection, keeping canonical order.
     * @return list<string>
     */
    private static function protegeList(?array $peerages): array
    {
        if ($peerages === null) {
            return self::ProtegePeerages();
        }
        return array_values(array_filter(self::ProtegePeerages(), fn ($p) => in_array($p, $peerages, true)));
    }

    private static function assertSqlAlias(string ...$aliases): void
    {
        foreach ($aliases as $al) {
            if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $al)) {
                throw new InvalidArgumentException('Bad SQL alias');
            }
        }
    }

    /** @param list<string> $list */
    private static function protegeInList(array $list): string
    {
        return "'" . implode("','", $list) . "'";
    }

    private static function protegeWaa(string $ma, string $a, string $ka): string
    {
        return "LOWER(COALESCE(NULLIF({$ma}.custom_name,''), {$ka}.name, {$a}.name)) LIKE '%woman%at%arms%'";
    }

    /**
     * SQL predicate: the row is a protégé/association award. See spec §7.
     * Literals come only from ProtegePeerages(); aliases are regex-validated.
     */
    public static function sqlProtegePredicate(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string
    {
        self::assertSqlAlias($ma, $a, $alias, $ka);
        $list = self::protegeList($peerages);
        if ($list === []) {
            return '(1 = 0)';
        }
        $eff = "COALESCE({$alias}.peerage, {$a}.peerage)";
        $in  = self::protegeInList($list);
        $sql = "({$eff} IN ({$in}) AND ({$ka}.kingdomaward_id IS NULL OR {$ka}.is_title = 1 OR {$alias}.award_id IS NOT NULL))";
        if (in_array('Man-At-Arms', $list, true)) {
            $sql .= ' OR ' . self::protegeWaa($ma, $a, $ka);
        }
        return '(' . $sql . ')';
    }

    /** SQL expression: the effective peerage, legacy Woman-at-Arms rows folded under Man-At-Arms. */
    public static function sqlProtegePeerage(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string
    {
        self::assertSqlAlias($ma, $a, $alias, $ka);
        $list = self::protegeList($peerages);
        if ($list === []) {
            return 'NULL';
        }
        $eff = "COALESCE({$alias}.peerage, {$a}.peerage)";
        $in  = self::protegeInList($list);
        $sql = "(CASE WHEN {$eff} IN ({$in}) THEN {$eff}";
        if (in_array('Man-At-Arms', $list, true)) {
            $sql .= ' WHEN ' . self::protegeWaa($ma, $a, $ka) . " THEN 'Man-At-Arms'";
        }
        return $sql . " ELSE {$eff} END)";
    }

    /** SQL expression: sort key following the (intersected) list order. */
    public static function sqlProtegeOrder(string $ma = 'ma', string $a = 'a', string $alias = 'alias', string $ka = 'ka', ?array $peerages = null): string
    {
        $list = self::protegeList($peerages);
        if ($list === []) {
            self::assertSqlAlias($ma, $a, $alias, $ka);
            return '1';
        }
        $sql = '(CASE ' . self::sqlProtegePeerage($ma, $a, $alias, $ka, $peerages);
        foreach ($list as $i => $p) {
            $sql .= " WHEN '{$p}' THEN " . ($i + 1);
        }
        return $sql . ' ELSE ' . (count($list) + 1) . ' END)';
    }

    /**
     * Self-service beltline pathways: recipient rank => peerages the SPONSOR must
     * currently hold (any one). Lord's Page and every Master/noble path are
     * deliberately absent. Officers recording through the award modal are not bound by this.
     * @return array<string, list<string>>
     */
    public static function BeltlineSponsorMatrix(): array
    {
        return [
            'Squire'      => ['Knight'],
            'Man-At-Arms' => ['Knight', 'Squire'],
            'Page'        => ['Knight', 'Squire', 'Man-At-Arms'],
            'Apprentice'  => ['Paragon'],
        ];
    }

    /** @return list<string> ['Squire', 'Man-At-Arms', 'Page', 'Apprentice'] */
    public static function BeltlineSelfServiceRanks(): array
    {
        return array_keys(self::BeltlineSponsorMatrix());
    }

    /**
     * Pure: which self-service ranks a sponsor holding $held peerages may give, in matrix order.
     * @param list<string> $held
     * @return list<string>
     */
    public static function BeltlineSponsorRanksFor(array $held): array
    {
        $matrix = self::BeltlineSponsorMatrix();
        return array_values(array_filter(self::BeltlineSelfServiceRanks(), fn ($r) => array_intersect($matrix[$r], $held) !== []));
    }

    /** Plain-language refusal for a rank the sponsor can't give. */
    public static function BeltlineSponsorIneligibleText(string $rank, string $sponsorPersona): string
    {
        $matrix = self::BeltlineSponsorMatrix();
        if (!isset($matrix[$rank])) {
            return "That title can't be used for this association.";
        }
        $names = ['Knight' => 'Knight', 'Squire' => 'Squire', 'Man-At-Arms' => 'Person-at-Arms', 'Paragon' => 'Paragon'];
        $holders = array_map(fn ($h) => $names[$h], $matrix[$rank]);
        $last = array_pop($holders);
        $joined = $holders === [] ? $last : implode(', ', $holders) . ' or ' . $last;
        $one = self::ProtegePeerageLabels()[$rank]['one'];
        $art = preg_match('/^[aeiou]/i', $one) ? 'An' : 'A';
        return "{$art} {$one} is taken by a {$joined}. No such award is on record for {$sponsorPersona}, so they can't take one here. A Kingdom officer can record it.";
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
        if ($request['IsLadder'] == 'Ladder') {
            $ladder_clause = " and ka.is_ladder = 1";
        } elseif ($request['IsLadder'] == 'NonLadder') {
            $ladder_clause = " and ka.is_ladder = 0";
        }
        if ($request['IsTitle'] == 'Title') {
            $ladder_clause = " and is_title = 1";
        } elseif ($request['IsTitle'] == 'NonTitle') {
            $ladder_clause = " and is_title = 0";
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
			  AND (peerage IN ('Page','Lords-Page','Squire','Man-At-Arms','Master','Knight','Apprentice') OR is_title = 1)
			ORDER BY FIELD(peerage,'Knight','Master','Squire','Man-At-Arms','Lords-Page','Page','Apprentice') DESC, is_title DESC, name ASC";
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
                if (in_array($r->peerage, ['Page','Lords-Page','Squire','Man-At-Arms','Master','Knight','Apprentice'], true)) {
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
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_CREATE)) {
            $this->log->Write('Award', $mundane_id, LOG_ADD, $request);
            $this->award->clear();
            $this->award->name = $request['Name'];
            $this->award->is_ladder = $request['IsLadder'];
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
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
            $this->log->Write('Award', $mundane_id, LOG_EDIT, $request);
            $this->award->clear();
            $this->award->award_id = $request['AwardId'];
            if ($this->kingdomaward->find()) {
                $this->award->name = $request['Name'];
                $this->award->is_ladder = $request['IsLadder'];
                $this->award->is_title = $request['IsTitle'];
                $this->award->title_class = $request['TitleClass'];
                $this->award->peerage = $request['Peerage'];
                $this->award->officer_role = $request['OfficerRole'];
                $this->award->award->save();

            } else {
                return InvalidParameter();
            }
        } else {
            return NoAuthorization();
        }
    }

    public function RemoveAward($request)
    {
        if (($mundane_id = Ork3::$Lib->authorization->IsAuthorized($request['Token'])) > 0
                && Ork3::$Lib->authorization->HasAuthority($mundane_id, AUTH_ADMIN, 0, AUTH_EDIT)) {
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
        $this->create_award('Apprentice', 0, 1, 15, 'Apprentice');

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

        if (in_array((int) ($award['KingdomAwardId'] ?? 0), $pseudoLadderIds, true)) {
            return 'Ladder Awards';
        }
        if ($sysName === 'Custom Award' || $sysName === 'Custom Title') {
            return 'Custom';
        }
        if (!empty($award['IsLadder'])) {
            return 'Ladder Awards';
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
        if (in_array($award['Peerage'] ?? '', self::ProtegePeerages(), true)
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
            'Ladder Awards',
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
            $buckets[self::OptionGroupLabelFor($award, $pseudoLadderIds)][] = $award;
        }

        $groups = [];
        foreach (self::OptionGroupOrder() as $label) {
            if ($buckets[$label] !== []) {
                $groups[] = ['Label' => $label, 'Items' => $buckets[$label]];
            }
        }

        return [
            'Status' => Success(),
            'Groups' => $groups,
            'StandaloneOptions' => $buckets['Custom'],
            'PseudoLadderIds' => $pseudoLadderIds,
        ];
    }

    public function GetAwardOptionListHtml(int $kingdomId = 0, $officerRole = null)
    {
        $cacheKey = Ork3::$Lib->ghettocache->key([
            'KingdomId' => (int) $kingdomId,
            'OfficerRole' => $officerRole,
        ]);
        if (($cached = Ork3::$Lib->ghettocache->get(__CLASS__ . '.GetAwardOptionListHtml', $cacheKey, 1200)) !== false) {
            return $cached;
        }

        $grouped = $this->GetAwardOptionGroups([
            'KingdomId' => (int) $kingdomId,
            'OfficerRole' => $officerRole,
        ]);
        if (($grouped['Status']['Status'] ?? 1) != 0) {
            return false;
        }

        $pseudoLadderIds = $grouped['PseudoLadderIds'] ?? self::pseudoLadderKingdomAwardIds();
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
                if ($label === 'Ladder Awards') {
                    $isPseudo = in_array((int) ($award['KingdomAwardId'] ?? 0), $pseudoLadderIds, true);
                    $awardId = $isPseudo ? 0 : ($award['AwardId'] ?? 0);
                    $extra = " data-is-ladder='1' data-award-id='" . htmlspecialchars($awardId, ENT_QUOTES) . "'";
                } elseif ($label === 'Masterhoods') {
                    $extra = " data-award-id='" . htmlspecialchars((int) ($award['AwardId'] ?? 0), ENT_QUOTES) . "' data-peerage='Master'";
                }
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
            $options .= "<option value='" . htmlspecialchars($award['KingdomAwardId'], ENT_QUOTES) . "'" . $dataAttrs . ">" . htmlspecialchars($kaName, ENT_QUOTES) . "</option>";
        }

        return Ork3::$Lib->ghettocache->cache(__CLASS__ . '.GetAwardOptionListHtml', $cacheKey, $options);
    }

    /**
     * Kingdom-original awards that behave as ladders but have no backing
     * ork_award row, so a.is_ladder can never be 1 for them. Membership here
     * is the ONLY thing that makes the rank picker appear for such an award.
     *
     * This list is hardcoded kingdomaward_ids and therefore goes stale every
     * time a kingdom invents (or re-creates) a ladder award -- it is why
     * Painted Skies' Hunter (7513) silently lost its ranks. The replacement,
     * reading ork_kingdomaward.is_ladder instead, is written but unmerged on
     * Tobias/feature/kingdom-ladder-awards (be5c0314); note its migration
     * re-adds the is_ladder column, which has existed since 2014, so it needs
     * fixing before it runs. Until that lands, new ladder awards must be added
     * here by hand.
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
            6576, // Order of the Archer (Iron Mountains) -- added 2026-12-31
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
     * Each kingdom has its own kingdomaward row for the same award, and a
     * recommendation keeps the row of the kingdom it was written in. This finds
     * $kingdomId's own row for each of $kaIds, so an award recommended before a
     * player changed kingdoms (or before their principality formed) can be given
     * where they are now. In order:
     *   1. a row already in $kingdomId is its own counterpart;
     *   2. the same kingdom-original ladder, under any name (Hunter, Marksman,
     *      Sharpshooter and Archer are one: pseudoLadderEquivalenceGroups());
     *   3. the same catalog award_id, unless it is one that unrelated awards share;
     *      several rows on that award_id are told apart by name;
     *   4. the same name. Never "Custom Award" / "Custom Title": those say nothing
     *      about which honor was meant.
     * Only a single match counts. An id with none, or several, is left out.
     *
     * Underscored to stay off the JSON service, like the dangling-officer group.
     *
     * @param array<int> $kaIds
     * @return array<int, array{KingdomAwardId: int, Name: string}> keyed by the ids passed in
     */
    public function kingdom_counterparts(array $kaIds, int $kingdomId): array
    {
        $kaIds = array_values(array_unique(array_filter(array_map('intval', $kaIds))));
        if (!$kaIds || $kingdomId <= 0) {
            return [];
        }
        $shared  = $this->sharedAwardIds();
        $sources = [];
        $targets = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.kingdom_id, ka.award_id,
                    IFNULL(NULLIF(ka.name, \'\'), a.name) AS award_name
               FROM ' . DB_PREFIX . 'kingdomaward ka
               LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
              WHERE ka.kingdom_id = ' . $kingdomId . '
                 OR ka.kingdomaward_id IN (' . implode(',', $kaIds) . ')'
        );
        if ($rs) {
            while ($rs->Next()) {
                $id  = (int) $rs->kingdomaward_id;
                $row = [
                    'KingdomAwardId' => $id,
                    'Name'           => (string) $rs->award_name,
                    'Key'            => mb_strtolower(trim((string) $rs->award_name)),
                    'AwardId'        => (int) $rs->award_id,
                ];
                $sources[$id] = $row;
                if ((int) $rs->kingdom_id === $kingdomId) {
                    $targets[$id] = $row;
                }
            }
        }

        $groups = null;
        $out    = [];
        foreach ($kaIds as $kaId) {
            $source = $sources[$kaId] ?? null;
            if ($source === null) {
                continue;
            }
            $match = $targets[$kaId] ?? null;
            if ($match === null) {
                $groups ??= $this->pseudoLadderEquivalenceGroups();
                $match = self::pick_counterpart($source, $targets, $groups, $shared);
            }
            if ($match !== null) {
                $out[$kaId] = ['KingdomAwardId' => $match['KingdomAwardId'], 'Name' => $match['Name']];
            }
        }

        return $out;
    }

    /** Steps 2-4 of kingdom_counterparts() for one row; null when no single row matches. */
    private static function pick_counterpart(array $source, array $targets, array $groups, array $sharedAwardIds): ?array
    {
        $only = static fn (array $rows): ?array => count($rows) === 1 ? reset($rows) : null;

        foreach ($groups as $group) {
            if (in_array($source['KingdomAwardId'], $group['KaIds'], true)) {
                $members = array_intersect_key($targets, array_flip($group['KaIds']));
                if ($members) {
                    return $only($members);
                }
            }
        }

        $named = static fn (array $rows): array => array_filter($rows, static fn ($t) => $t['Key'] === $source['Key']);
        if (!in_array($source['AwardId'], $sharedAwardIds, true)) {
            $same = array_filter($targets, static fn ($t) => $t['AwardId'] === $source['AwardId']);
            if ($same) {
                return $only($same) ?? $only($named($same));
            }
        }
        if (in_array($source['Key'], ['', 'custom award', 'custom title'], true)) {
            return null;
        }

        return $only($named($targets));
    }

    /**
     * Every kingdomaward_id whose counterpart in $kaId's kingdom is $kaId, and $kaId
     * itself: the rows that name this same award. For matching recommendations, court
     * lines and held awards that may carry another kingdom's row.
     *
     * @return list<int> never empty for a valid id
     */
    public function same_award_ids(int $kaId): array
    {
        if ($kaId <= 0) {
            return [];
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT ka.kingdom_id, ka.award_id, IFNULL(NULLIF(ka.name, \'\'), a.name) AS award_name
               FROM ' . DB_PREFIX . 'kingdomaward ka
               LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id
              WHERE ka.kingdomaward_id = ' . $kaId . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return [$kaId];
        }
        $kingdomId = (int) $rs->kingdom_id;
        $awardId   = (int) $rs->award_id;
        $name      = trim((string) $rs->award_name);

        // Wide net first; kingdom_counterparts() then decides.
        $candidates = [$kaId];
        foreach ($this->pseudoLadderEquivalenceGroups() as $group) {
            if (in_array($kaId, $group['KaIds'], true)) {
                $candidates = array_merge($candidates, $group['KaIds']);
            }
        }
        $or = [];
        if ($name !== '') {
            $or[] = "TRIM(ka.name) = '" . addslashes($name) . "'";
        }
        if (!in_array($awardId, $this->sharedAwardIds(), true)) {
            $or[] = 'ka.award_id = ' . $awardId;
        }
        if ($or) {
            $this->db->Clear();
            $rs = $this->db->DataSet(
                'SELECT ka.kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ka WHERE ' . implode(' OR ', $or)
            );
            if ($rs) {
                while ($rs->Next()) {
                    $candidates[] = (int) $rs->kingdomaward_id;
                }
            }
        }

        $ids = [$kaId];
        foreach ($this->kingdom_counterparts($candidates, $kingdomId) as $id => $match) {
            if ($match['KingdomAwardId'] === $kaId && $id !== $kaId) {
                $ids[] = $id;
            }
        }

        return $ids;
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

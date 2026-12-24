<?php

class Model_Award extends Model
{
    public function __construct()
    {
        parent::__construct();
        $this->Award = new APIModel('Award');
        $this->Kingdom = new APIModel('Kingdom');
    }

    public function fetch_award_option_list($kingdom_id = 0, $officer_role = null)
    {
        return $this->_award()->GetAwardOptionListHtml((int) $kingdom_id, $officer_role);
    }

    /**
     * Thin wrappers over the domain rule in Award::officer_names_from() /
     * Award::is_dangling_row_an_officer(), kept for the existing unit tests that
     * address them through this model.
     *
     * @param array<int, array<string, mixed>> $awards
     * @return array<string, true>
     */
    public static function officerNamesFromForTest(array $awards): array
    {
        return Award::officer_names_from($awards);
    }

    /**
     * @param array<string, true> $officerNames
     */
    public static function isDanglingRowAnOfficer(string $name, array $officerNames): bool
    {
        return Award::is_dangling_row_an_officer($name, $officerNames);
    }

    private function _award(): Award
    {
        return new Award();
    }

    /** The pseudo-ladder siblings DTO: see Award::pseudoLadderSiblings(). */
    public function pseudo_ladder_siblings(): array
    {
        return $this->_award()->pseudoLadderSiblings();
    }

    // Presentation shaping for the Court Planner ad-hoc Add Award/Title pickers.
    // Classification itself is owned by Award::GetAwardOptionGroups() (lib layer)
    // — the same source the player Add Award modal's <optgroup> HTML is built
    // from — so the two pickers can never drift apart. This method only reshapes
    // that result into ordered groups of option arrays (instead of HTML) and
    // splits the standalone Custom bucket into Custom Award / Custom Title.
    public function fetch_award_option_groups($kingdom_id = 0, $officer_role = null)
    {
        $cacheFor = ['KingdomId' => (int)$kingdom_id, 'OfficerRole' => $officer_role];
        if (($cached = $this->_award()->cachedOptionGroups(__CLASS__ . '.' . __FUNCTION__, $cacheFor, 1200)) !== false) {
            return $cached;
        }

        $grouped = $this->_award()->GetAwardOptionGroups([
            'KingdomId'   => (int)$kingdom_id,
            'OfficerRole' => $officer_role,
        ]);
        if (($grouped['Status']['Status'] ?? 1) != 0) {
            return false;
        }

        $pseudoLadderIds = $grouped['PseudoLadderIds'] ?? Award::pseudoLadderKingdomAwardIds();

        // Split the ungrouped Custom bucket into award-type vs title-type groups
        // (they render as their own group headers per the Court modal scoping).
        $customAward = $customTitle = [];
        foreach (($grouped['StandaloneOptions'] ?? []) as $award) {
            $sysName = $award['AwardName'] ?? $award['KingdomAwardName'];
            if ($sysName === 'Custom Title') {
                $customTitle[] = $award;
            } else {
                $customAward[] = $award;
            }
        }

        $byLabel = [];
        foreach (($grouped['Groups'] ?? []) as $g) {
            $byLabel[$g['Label']] = $g['Items'];
        }

        // Award::GetAwardOptionGroups() emits ladders as two groups -- 'Official
        // Ladder Awards' then 'Kingdom Ladder Awards' (ork_kingdomaward.is_ladder).
        // The Court pickers show ONE 'Ladder Awards' group (CP_AWARD_GROUPS in
        // Court_detail.tpl), so fold both into it here, official first; without
        // this the group is empty and no ladder award can be picked at all. A
        // plain 'Ladder Awards' group is still honoured should the lib emit one.
        $kingdomLadderItems = $byLabel['Kingdom Ladder Awards'] ?? [];
        $ladderItems = array_merge(
            $byLabel['Ladder Awards'] ?? [],
            $byLabel['Official Ladder Awards'] ?? [],
            $kingdomLadderItems
        );
        // A kingdom ladder has no official award behind it (ka.award_id is 0 or the
        // shared "Custom Award" placeholder), so it gets the same AwardId = 0
        // treatment below as a member of the legacy pseudo-ladder list.
        $kingdomLadderIds = [];
        foreach ($kingdomLadderItems as $award) {
            $kingdomLadderIds[] = (int)($award['KingdomAwardId'] ?? 0);
        }

        // Ordered groups: [label, items, isTitle, isLadderGroup]. Award-vs-Title
        // is derived from the group (isTitle flag), matching the spec.
        $groupsOrdered = [
            ['Ladder Awards',    $ladderItems,                        false, true],
            ['Custom Award',     $customAward,                        false, false],
            ['Custom Title',     $customTitle,                        true,  false],
            ['Knighthoods',      $byLabel['Knighthoods'] ?? [],       true,  false],
            ['Masterhoods',      $byLabel['Masterhoods'] ?? [],       true,  false],
            ['Paragons',         $byLabel['Paragons'] ?? [],          true,  false],
            ['Noble Titles',     $byLabel['Noble Titles'] ?? [],      true,  false],
            ['Associate Titles', $byLabel['Associate Titles'] ?? [],  true,  false],
            ['Other',            $byLabel['Other'] ?? [],             false, false],
        ];

        $result = [];
        foreach ($groupsOrdered as $g) {
            list($label, $items, $isTitle, $isLadderGroup) = $g;
            if (empty($items)) {
                continue;
            }
            $opts = [];
            foreach ($items as $award) {
                $isPseudo = in_array((int)($award['KingdomAwardId'] ?? 0), $pseudoLadderIds)
                    || in_array((int)($award['KingdomAwardId'] ?? 0), $kingdomLadderIds, true);
                $awardId  = ($isLadderGroup && $isPseudo) ? 0 : (int)($award['AwardId'] ?? 0);
                $opts[] = [
                    'KingdomAwardId' => (int)($award['KingdomAwardId'] ?? 0),
                    'Name'           => (string)($award['KingdomAwardName'] ?? ($award['AwardName'] ?? '')),
                    'IsLadder'       => $isLadderGroup ? true : !empty($award['IsLadder']),
                    'IsTitle'        => (bool)$isTitle,
                    'AwardId'        => $awardId,
                ];
            }
            $result[] = ['label' => $label, 'options' => $opts];
        }

        return $this->_award()->cacheOptionGroups(__CLASS__ . '.' . __FUNCTION__, $cacheFor, $result);
    }

    /**
     * The (i) award-info modal on the player profile: granted recommendations and
     * the court line behind one award, filtered for $viewer (0 = anonymous) by
     * AwardProvenance itself. Null when the award is missing or revoked.
     */
    public function award_provenance($awards_id, $viewer)
    {
        return Ork3::$Lib->awardprovenance->award_provenance((int)$awards_id, (int)$viewer);
    }
}

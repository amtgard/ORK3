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

        // Ordered groups: [label, items, isTitle, isLadderGroup]. Award-vs-Title
        // is derived from the group (isTitle flag), matching the spec.
        $groupsOrdered = [
            ['Ladder Awards',    $byLabel['Ladder Awards'] ?? [],     false, true],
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
                $isPseudo = in_array((int)($award['KingdomAwardId'] ?? 0), $pseudoLadderIds);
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

    /**
     * Photo counts for the profile's award rows, in one query.
     *
     * @param int[] $awards_ids
     * @return array<int, int> awards_id => count; awards with none are absent
     */
    public function award_photo_counts(array $awards_ids)
    {
        return Ork3::$Lib->awardphoto->countsForAwards($awards_ids);
    }

    /**
     * Attach a photo to a recommendation ($post['Kind'] = 'rec'), a granted award
     * ('award') or the uploader's own Artisan Portfolio ('portfolio'). The viewer
     * comes from the session Token, never from the request. $file is the $_FILES
     * entry for the upload. $post['Artisans'] (comma list) is passed on only when
     * the request had it: absent means "apply the defaults". $post['ArtisanNotes']
     * (JSON object id => note) applies on top.
     *
     * @return array{Status:int,Error:string,Photo?:array}
     */
    public function award_photo_upload(array $post, array $file, $token)
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);
        if ($viewer <= 0) {
            return ['Status' => AwardPhoto::STATUS_NO_AUTH, 'Error' => 'You must be logged in to add a photo.'];
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $tooBig = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            return ['Status' => AwardPhoto::STATUS_INVALID,
                'Error' => $tooBig ? 'That image is too large (max 2 MB).' : 'No file was uploaded.'];
        }
        $bad = $this->bad_caption($post);
        if ($bad !== null) {
            return $bad;
        }
        $id       = (int) ($post['Id'] ?? 0);
        $caption  = $post['Caption'] ?? '';
        $tmp      = (string) ($file['tmp_name'] ?? '');
        $kind     = (string) ($post['Kind'] ?? '');
        $artisans = $this->posted_text($post, 'Artisans');
        $notes    = $this->posted_text($post, 'ArtisanNotes');
        if ($kind === 'rec') {
            return Ork3::$Lib->awardphoto->addToRecommendation($viewer, $id, $tmp, $caption, $artisans, $notes);
        }
        if ($kind === 'award') {
            return Ork3::$Lib->awardphoto->addToAward($viewer, $id, $tmp, $caption, $artisans, $notes);
        }
        if ($kind === 'portfolio') {
            return Ork3::$Lib->awardphoto->addToPortfolio($viewer, $tmp, $caption, $artisans, (int) ($post['MadeForId'] ?? 0), $notes);
        }

        return ['Status' => AwardPhoto::STATUS_INVALID, 'Error' => 'Unknown photo target.'];
    }

    /**
     * Remove a photo. AwardPhoto::delete decides who may.
     *
     * @return array{Status:int,Error:string,Photo?:array}
     */
    public function award_photo_delete(array $post, $token)
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);

        return Ork3::$Lib->awardphoto->delete($viewer, (int) ($post['PhotoId'] ?? 0));
    }

    /**
     * Edit a photo ($post: PhotoId and any of Artisans, ArtisanNotes, Caption, MadeForId; an
     * absent key is left alone). AwardPhoto::edit decides who may.
     *
     * @return array{Status:int,Error:string,Photo?:array}
     */
    public function award_photo_edit(array $post, $token)
    {
        $viewer   = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);
        $artisans = $this->posted_text($post, 'Artisans');
        $bad      = $this->bad_caption($post);
        if ($bad !== null) {
            return $bad;
        }
        $caption = $post['Caption'] ?? null;
        $madeFor = null;
        if (array_key_exists('MadeForId', $post)) {
            // -1 is refused as an unknown player; anything that is not digits reads as that.
            $raw     = is_scalar($post['MadeForId']) ? (string) $post['MadeForId'] : '';
            $madeFor = ctype_digit($raw) ? (int) $raw : -1;
        }

        return Ork3::$Lib->awardphoto->edit($viewer, (int) ($post['PhotoId'] ?? 0), $artisans, $caption, $madeFor, $this->posted_text($post, 'ArtisanNotes'));
    }

    /** The refusal for a Caption[]=... request (a cast would save "Array"), else null. */
    private function bad_caption(array $post): ?array
    {
        if (!array_key_exists('Caption', $post) || is_string($post['Caption'])) {
            return null;
        }

        return ['Status' => AwardPhoto::STATUS_INVALID, 'Error' => 'That caption could not be read.'];
    }

    /** $post[$field] as sent, null when absent; a non-string (Artisans[]=...) reads as '-', which both parsers refuse. */
    private function posted_text(array $post, string $field): ?string
    {
        if (!array_key_exists($field, $post)) {
            return null;
        }

        return is_string($post[$field]) ? $post[$field] : '-';
    }

    /** Hide or show a portfolio item ($post: PhotoId, Hide '1'|'0', MundaneId 0 = the viewer's). */
    public function award_photo_hide(array $post, $token)
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);
        $hide   = (string) (is_scalar($post['Hide'] ?? null) ? $post['Hide'] : '');
        if ($viewer > 0 && $hide !== '0' && $hide !== '1') {
            return ['Status' => AwardPhoto::STATUS_INVALID, 'Error' => 'Say whether to hide or show the photo.'];
        }

        return Ork3::$Lib->awardphoto->hide($viewer, (int) ($post['PhotoId'] ?? 0), $hide === '1', (int) ($post['MundaneId'] ?? 0));
    }

    /** Approve a tag ($post: PhotoId, MundaneId 0 = the viewer, Seen = the item's key; without it nothing is approved). */
    public function award_photo_approve_tag(array $post, $token)
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);

        return Ork3::$Lib->awardphoto->approveTag(
            $viewer,
            (int) ($post['PhotoId'] ?? 0),
            (int) ($post['MundaneId'] ?? 0),
            is_string($post['Seen'] ?? null) ? $post['Seen'] : ''
        );
    }

    /** Remove a tag ($post: PhotoId, MundaneId 0 = the viewer's own). */
    public function award_photo_untag_me(array $post, $token)
    {
        $viewer = (int) Ork3::$Lib->authorization->IsAuthorized((string) $token);

        return Ork3::$Lib->awardphoto->untagMe($viewer, (int) ($post['PhotoId'] ?? 0), (int) ($post['MundaneId'] ?? 0));
    }

    /** One page of an Artisan Portfolio; null when there is no such player. */
    public function artisan_portfolio(int $mundane_id, int $viewer, int $offset = 0)
    {
        return Ork3::$Lib->artisanportfolio->page($mundane_id, $viewer, $offset);
    }

    /** The profile's portfolio card: {Total, Latest, PendingCount}. */
    public function artisan_portfolio_summary(int $mundane_id, int $viewer): array
    {
        return Ork3::$Lib->artisanportfolio->summary($mundane_id, $viewer);
    }
}

<?php

declare(strict_types=1);

/**
 * H-02 fixture: two unrelated kingdoms A and B, and a principality P under A, each built by the same side builder so
 * every object kind exists on every side with the same shape:
 *
 *   kingdom, park, park2; players member, member2 (both home park), author (home park, writes the recommendation and
 *   its second, holds the bonus-granter row), parkOfficer (create on park), kingdomOfficer (create on kingdom and the
 *   seated Monarch),
 *   unitOwner (create on unit and unit2);
 *   unit, unit2, unit_member; event (published, owned by kingdomOfficer) with occurrence, event_staff, schedule_item;
 *   draft_event with draft_occurrence; court (kingdom court) with court_line, court_note, court_artisan;
 *   survey (draft, kingdom scope) with survey_page, survey_question, survey_image; qual_question, qual_set,
 *   qual_attempt and qual_open_attempt (of member); recommendation (member, by author) and rec_second (by author);
 *   milestone, note, dues, award_row, revoked_award, attendance (all of member); park_day, kingdom_award,
 *   attendance_link (park), calendar_item (kingdom, officer-only), bonus_category (kingdom), bonus_credit (member),
 *   bonus_granter (author), notification (member); grants park_grant, kingdom_grant, unit_grant, event_grant.
 *
 * Plus one ORK admin (global grant only, home park of B) and a second admin who also holds a create grant on kingdom A.
 * $sides['A'|'B'|'P'] hold the ids by those names. privateKingdom() adds a kingdom that keeps its recommendations private.
 *
 * Everything inserted is removed by cleanup(), and so is every row the code under test wrote about the fixture's own
 * players, parks and kingdoms (scoped deletes: parallel worktrees share the database). fingerprint() is a
 * checksum of every row the fixture scopes reach, so a test can prove a refused write changed nothing.
 */
final class TwoKingdomFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    /** @var array<string,array<string,int>> side label => name => id */
    public array $sides = [];
    public int $admin;
    /** A second ORK admin who also holds a real create grant on kingdom A (RT-28). */
    public int $adminWithGrant;
    /** A real award id (the kingdom awards point at it). */
    public int $awardId;
    /** @var list<int> */
    private array $players = [];

    /** Tables fingerprint() reads, with the scope column(s) that tie a row to the fixture. */
    private const FINGERPRINT = [
        'kingdom' => 'kingdom_id IN (:kingdoms)',
        'park' => 'park_id IN (:parks) OR kingdom_id IN (:kingdoms)',
        'mundane' => 'mundane_id IN (:players) OR park_id IN (:parks) OR kingdom_id IN (:kingdoms)',
        'authorization' => 'mundane_id IN (:players) OR park_id IN (:parks) OR kingdom_id IN (:kingdoms) OR unit_id IN (:units) OR event_id IN (:events)',
        'officer' => 'kingdom_id IN (:kingdoms) OR park_id IN (:parks) OR mundane_id IN (:players)',
        'configuration' => "(type = 'Kingdom' AND id IN (:kingdoms)) OR (type = 'Park' AND id IN (:parks)) OR (type = 'Unit' AND id IN (:units)) OR (type = 'Event' AND id IN (:events))",
        'event' => 'event_id IN (:events) OR kingdom_id IN (:kingdoms) OR park_id IN (:parks)',
        'event_calendardetail' => 'event_id IN (:events)',
        'event_staff' => 'event_calendardetail_id IN (SELECT event_calendardetail_id FROM ork_event_calendardetail WHERE event_id IN (:events)) OR mundane_id IN (:players)',
        'event_schedule' => 'event_calendardetail_id IN (SELECT event_calendardetail_id FROM ork_event_calendardetail WHERE event_id IN (:events))',
        'court' => 'kingdom_id IN (:kingdoms) OR park_id IN (:parks)',
        'court_award' => 'court_id IN (:courts) OR mundane_id IN (:players)',
        'court_note' => 'court_id IN (:courts)',
        'court_award_artisan' => 'court_award_id IN (SELECT court_award_id FROM ork_court_award WHERE court_id IN (:courts))',
        'survey' => "(scope_type = 'kingdom' AND scope_id IN (:kingdoms)) OR (scope_type = 'park' AND scope_id IN (:parks))",
        'survey_page' => 'survey_id IN (:surveys)',
        'survey_question' => 'survey_id IN (:surveys)',
        'survey_image' => 'survey_id IN (:surveys)',
        'qual_question' => 'kingdom_id IN (:kingdoms)',
        'qual_question_set' => 'kingdom_id IN (:kingdoms)',
        'qual_attempt' => 'kingdom_id IN (:kingdoms) OR player_id IN (:players)',
        'qual_open_attempt' => 'kingdom_id IN (:kingdoms) OR player_id IN (:players)',
        'qual_manager' => 'kingdom_id IN (:kingdoms) OR mundane_id IN (:players)',
        'unit' => 'unit_id IN (:units)',
        'unit_mundane' => 'unit_id IN (:units) OR mundane_id IN (:players)',
        'recommendations' => 'mundane_id IN (:players) OR recommended_by_id IN (:players)',
        'recommendation_seconds' => 'supporter_mundane_id IN (:players) OR recommendations_id IN (:recs)',
        'player_milestones' => 'mundane_id IN (:players)',
        'parkday' => 'park_id IN (:parks)',
        'kingdomaward' => 'kingdom_id IN (:kingdoms)',
        'awards' => 'mundane_id IN (:players) OR stripped_from IN (:players)',
        'attendance' => 'mundane_id IN (:players) OR park_id IN (:parks) OR kingdom_id IN (:kingdoms) OR event_id IN (:events)',
        'attendance_link' => 'kingdom_id IN (:kingdoms) OR park_id IN (:parks) OR event_id IN (:events)',
        'calendar_item' => 'kingdom_id IN (:kingdoms) OR park_id IN (:parks)',
        'mundane_note' => 'mundane_id IN (:players)',
        'dues' => 'mundane_id IN (:players) OR park_id IN (:parks) OR kingdom_id IN (:kingdoms)',
        'bonus_credit_category' => "scope_type = 'kingdom' AND scope_id IN (:kingdoms)",
        'bonus_credit' => 'mundane_id IN (:players)',
        'bonus_credit_granter' => 'kingdom_id IN (:kingdoms) OR mundane_id IN (:players)',
        'bonus_credit_adoption' => 'kingdom_id IN (:kingdoms)',
        'bonus_credit_kingdom_setting' => 'kingdom_id IN (:kingdoms)',
        'notification' => 'mundane_id IN (:players)',
        // H-13: write routes whose refusal comes from the domain wrote here unwatched.
        'event_rsvp' => 'event_calendardetail_id IN (SELECT event_calendardetail_id FROM ork_event_calendardetail WHERE event_id IN (:events)) OR mundane_id IN (:players)',
        'qual_config' => 'kingdom_id IN (:kingdoms)',
        'survey_response' => 'survey_id IN (:surveys) OR mundane_id IN (:players)',
        'survey_credit' => 'survey_id IN (:surveys)',
        'survey_credit_grant' => 'survey_id IN (:surveys) OR mundane_id IN (:players)',
        'selfreg_link' => 'park_id IN (:parks)',
    ];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = 'H02' . bin2hex(random_bytes(3));
        $this->awardId = (int) $pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn()
            ?: (int) $pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'award ORDER BY award_id LIMIT 1')->fetchColumn();
        try {
            $this->sides['A'] = $this->side('A', 0);
            $this->sides['B'] = $this->side('B', 0);
            $this->sides['P'] = $this->side('P', $this->sides['A']['kingdom']);
            $this->admin = $this->player(['kingdom_id' => $this->sides['B']['kingdom'], 'park_id' => $this->sides['B']['park']], 'Admin');
            $this->grant($this->admin, [], 'admin');
            $this->adminWithGrant = $this->player(['kingdom_id' => $this->sides['B']['kingdom'], 'park_id' => $this->sides['B']['park']], 'AdminWithGrant');
            $this->grant($this->adminWithGrant, [], 'admin');
            $this->grant($this->adminWithGrant, ['kingdom_id' => $this->sides['A']['kingdom']], 'create');
        } catch (\Throwable $e) {
            $this->cleanup();
            throw $e;
        }
    }

    /** One side: every object kind, owned by that side's kingdom, park and players. @return array<string,int> */
    private function side(string $label, int $parentKingdom): array
    {
        $t = $this->tag . $label;
        $s = [];
        $s['kingdom'] = $this->fx->insert('kingdom', ['name' => "$t Kingdom", 'abbreviation' => 'HK', 'parent_kingdom_id' => $parentKingdom, 'active' => 'Active']);
        $s['park'] = $this->fx->insert('park', ['kingdom_id' => $s['kingdom'], 'name' => "$t Park", 'abbreviation' => 'HP', 'active' => 'Active']);
        $s['park2'] = $this->fx->insert('park', ['kingdom_id' => $s['kingdom'], 'name' => "$t Park2", 'abbreviation' => 'H2', 'active' => 'Active']);
        $home = ['kingdom_id' => $s['kingdom'], 'park_id' => $s['park']];
        foreach (['member', 'member2', 'author', 'parkOfficer', 'kingdomOfficer', 'unitOwner'] as $who) {
            $s[$who] = $this->player($home, "$label$who");
        }
        $s['park_grant'] = $this->grant($s['parkOfficer'], ['park_id' => $s['park']], 'create');
        $s['kingdom_grant'] = $this->grant($s['kingdomOfficer'], ['kingdom_id' => $s['kingdom']], 'create');
        // A seated Monarch too: officer-only calendar items and the officer lists read ork_officer, not grants.
        $s['kingdom_seat'] = $this->fx->insert('officer', ['kingdom_id' => $s['kingdom'], 'park_id' => 0, 'mundane_id' => $s['kingdomOfficer'], 'role' => 'Monarch', 'system' => 0, 'authorization_id' => $s['kingdom_grant']]);

        $unit = fn (string $n): int => $this->fx->insert('unit', ['type' => 'Company', 'name' => "$t $n", 'description' => '', 'history' => '', 'url' => '', 'active' => 'Active']);
        $s['unit'] = $unit('Unit');
        $s['unit2'] = $unit('Unit2');
        $s['unit_grant'] = $this->grant($s['unitOwner'], ['unit_id' => $s['unit']], 'create');
        $this->grant($s['unitOwner'], ['unit_id' => $s['unit2']], 'create');
        $s['unit_member'] = $this->fx->insert('unit_mundane', ['unit_id' => $s['unit'], 'mundane_id' => $s['member'], 'role' => 'member', 'title' => '', 'active' => 'Active']);
        $this->fx->insert('unit_mundane', ['unit_id' => $s['unit2'], 'mundane_id' => $s['member2'], 'role' => 'member', 'title' => '', 'active' => 'Active']);

        $event = fn (string $status, string $n): int => $this->fx->insert('event', [
            'kingdom_id' => $s['kingdom'], 'park_id' => $s['park'], 'mundane_id' => $s['kingdomOfficer'], 'unit_id' => 0, 'name' => "$t $n", 'status' => $status,
        ]);
        $occurrence = fn (int $event): int => $this->fx->insert('event_calendardetail', [
            'event_id' => $event, 'at_park_id' => $s['park'], 'current' => 1, 'event_start' => '2027-06-01 10:00:00', 'event_end' => '2027-06-02 16:00:00',
        ]);
        $s['event'] = $event('published', 'Event');
        $s['occurrence'] = $occurrence($s['event']);
        $s['draft_event'] = $event('draft', 'Draft');
        $s['draft_occurrence'] = $occurrence($s['draft_event']);
        $s['event_grant'] = $this->grant($s['member2'], ['event_id' => $s['event']], 'create');
        $s['event_staff'] = $this->fx->insert('event_staff', ['event_calendardetail_id' => $s['occurrence'], 'mundane_id' => $s['member2'], 'role_name' => 'Helper', 'can_manage' => 0, 'can_attendance' => 0, 'can_schedule' => 0, 'can_feast' => 0]);
        $s['schedule_item'] = $this->fx->insert('event_schedule', ['event_calendardetail_id' => $s['occurrence'], 'title' => "$t Item", 'start_time' => '2027-06-01 11:00:00', 'end_time' => '2027-06-01 12:00:00']);

        $s['kingdom_award'] = $this->fx->insert('kingdomaward', ['kingdom_id' => $s['kingdom'], 'award_id' => $this->awardId, 'name' => "$t Rose", 'is_ladder' => 1, 'is_title' => 0, 'reign_limit' => 0, 'month_limit' => 0, 'title_class' => 0]);
        $s['court'] = $this->fx->insert('court', ['kingdom_id' => $s['kingdom'], 'park_id' => 0, 'issued_by' => 'kingdom', 'name' => "$t Court", 'court_date' => '2027-06-01', 'status' => 'draft', 'mode' => 'plan', 'created_by' => $s['kingdomOfficer']]);
        $s['court_line'] = $this->fx->insert('court_award', ['court_id' => $s['court'], 'mundane_id' => $s['member'], 'kingdomaward_id' => $s['kingdom_award'], 'rank' => 1, 'sort_order' => 1, 'status' => 'planned']);
        $s['court_note'] = $this->fx->insert('court_note', ['court_id' => $s['court'], 'title' => "$t Note", 'details' => '', 'sort_order' => 1]);
        $s['court_artisan'] = $this->fx->insert('court_award_artisan', ['court_award_id' => $s['court_line'], 'mundane_id' => $s['member2'], 'contribution' => 'scroll']);

        $s['survey'] = $this->fx->insert('survey', [
            'scope_type' => 'kingdom', 'scope_id' => $s['kingdom'], 'title' => "$t Survey", 'slug' => strtolower($t) . bin2hex(random_bytes(4)),
            'status' => 'draft', 'created_by' => $s['kingdomOfficer'], 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
        $s['survey_page'] = $this->fx->insert('survey_page', ['survey_id' => $s['survey'], 'sort_order' => 0, 'title' => "$t Page"]);
        $s['survey_question'] = $this->fx->insert('survey_question', [
            'survey_id' => $s['survey'], 'page_id' => $s['survey_page'], 'sort_order' => 0, 'type' => 'short_text', 'prompt' => "$t Question",
            'settings' => json_encode(\SurveyTypes::defaultSettings('short_text')), 'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ]);
        $s['survey_image'] = $this->fx->insert('survey_image', ['survey_id' => $s['survey'], 'ext' => 'png', 'token' => bin2hex(random_bytes(8)), 'width' => 10, 'height' => 10, 'created_by' => $s['kingdomOfficer'], 'created_at' => gmdate('Y-m-d H:i:s')]);

        $s['qual_question'] = $this->fx->insert('qual_question', ['kingdom_id' => $s['kingdom'], 'test_type' => 'reeve', 'question_text' => "$t Question?", 'answer_mode' => 'single', 'status' => 'active']);
        $s['qual_set'] = $this->fx->insert('qual_question_set', ['kingdom_id' => $s['kingdom'], 'test_type' => 'reeve', 'name' => "$t Set", 'status' => 'draft']);
        $s['qual_attempt'] = $this->fx->insert('qual_attempt', ['player_id' => $s['member'], 'kingdom_id' => $s['kingdom'], 'test_type' => 'reeve', 'score_percent' => 50, 'pass_percent' => 80, 'set_name' => "$t Set", 'passed' => 0]);
        $s['qual_open_attempt'] = $this->fx->insert('qual_open_attempt', [
            'player_id' => $s['member'], 'kingdom_id' => $s['kingdom'], 'test_type' => 'reeve', 'question_ids' => '[]', 'served_answers' => '{}', 'checked_answers' => '{}',
            'created_at' => gmdate('Y-m-d H:i:s'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);

        $s['recommendation'] = $this->recommendation($s, $s['member'], $s['author']);
        $s['rec_second'] = $this->fx->insert('recommendation_seconds', ['recommendations_id' => $s['recommendation'], 'supporter_mundane_id' => $s['author'], 'notes' => 'seconded', 'created_at' => '2026-01-06 12:00:00']);
        $s['milestone'] = $this->fx->insert('player_milestones', ['mundane_id' => $s['member'], 'description' => "$t Milestone", 'milestone_date' => '2026-01-01']);
        $s['park_day'] = $this->fx->insert('parkday', ['park_id' => $s['park'], 'recurrence' => 'weekly', 'week_day' => 'Saturday', 'time' => '10:00:00', 'purpose' => 'fighter-practice']);
        $s['note'] = $this->fx->insert('mundane_note', ['mundane_id' => $s['member'], 'note' => "$t Note", 'description' => '', 'given_by' => 'H02', 'date' => '2026-01-01', 'date_complete' => '2026-01-01']);
        $s['dues'] = $this->fx->insert('dues', ['mundane_id' => $s['member'], 'kingdom_id' => $s['kingdom'], 'park_id' => $s['park'], 'created_by' => $s['parkOfficer'], 'terms' => 1, 'dues_from' => '2026-01-01', 'dues_until' => '2027-01-01', 'revoked' => 0]);
        $award = fn (array $extra): int => $this->fx->insert('awards', $extra + [
            'mundane_id' => $s['member'], 'kingdomaward_id' => $s['kingdom_award'], 'award_id' => $this->awardId, 'rank' => 1, 'date' => '2026-02-01',
            'given_by_id' => $s['kingdomOfficer'], 'by_whom_id' => $s['kingdomOfficer'], 'note' => '', 'at_park_id' => $s['park'], 'at_kingdom_id' => $s['kingdom'],
            'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2026-02-01 10:00:00', 'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0,
            'park_id' => $s['park'], 'kingdom_id' => $s['kingdom'],
        ]);
        $s['award_row'] = $award([]);
        $s['revoked_award'] = $award(['rank' => 2, 'revoked' => 1, 'revocation' => "$t revoked", 'revoked_by_id' => $s['kingdomOfficer'], 'revoked_at' => '2026-03-01 10:00:00']);
        $s['attendance'] = $this->fx->insert('attendance', [
            'mundane_id' => $s['member'], 'class_id' => 1, 'date' => '2026-03-07', 'date_year' => 2026, 'date_month' => 3, 'park_id' => $s['park'],
            'kingdom_id' => $s['kingdom'], 'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => "$t", 'by_whom_id' => $s['parkOfficer'],
            'entered_at' => '2026-03-07 12:00:00',
        ]);
        $s['attendance_link'] = $this->fx->insert('attendance_link', [
            'token' => bin2hex(random_bytes(12)), 'park_id' => $s['park'], 'kingdom_id' => 0, 'event_id' => null, 'event_calendardetail_id' => null, 'by_whom_id' => $s['parkOfficer'],
            'credits' => 1, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400), 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $s['calendar_item'] = $this->fx->insert('calendar_item', [
            'kingdom_id' => $s['kingdom'], 'park_id' => 0, 'name' => "$t Officer meeting", 'is_officer_only' => 1, 'is_locals_only' => 0,
            'event_start' => '2027-06-10 19:00:00', 'event_end' => '2027-06-10 21:00:00', 'created_by' => $s['kingdomOfficer'],
        ]);
        $s['bonus_category'] = $this->fx->insert('bonus_credit_category', ['scope_type' => 'kingdom', 'scope_id' => $s['kingdom'], 'name' => "$t Credit", 'default_credits' => 1, 'repeatable' => 1, 'created_by' => $s['kingdomOfficer'], 'created_at' => '2026-01-01 10:00:00']);
        $s['bonus_category2'] = $this->fx->insert('bonus_credit_category', ['scope_type' => 'kingdom', 'scope_id' => $s['kingdom'], 'name' => "$t Credit2", 'default_credits' => 1, 'repeatable' => 1, 'created_by' => $s['kingdomOfficer'], 'created_at' => '2026-01-01 10:00:00']);
        $s['bonus_credit'] = $this->fx->insert('bonus_credit', ['mundane_id' => $s['member'], 'class_id' => 1, 'credits' => 1, 'credit_date' => '2026-03-01', 'category_id' => $s['bonus_category'], 'note' => '', 'granted_by' => $s['kingdomOfficer'], 'granted_at' => '2026-03-01 10:00:00']);
        $s['bonus_granter'] = $this->fx->insert('bonus_credit_granter', ['kingdom_id' => $s['kingdom'], 'mundane_id' => $s['author'], 'category_id' => $s['bonus_category'], 'added_by' => $s['kingdomOfficer'], 'added_at' => '2026-01-01 10:00:00']);
        $s['notification'] = $this->fx->insert('notification', ['mundane_id' => $s['member'], 'type' => 'h02', 'message' => "$t notice", 'created_at' => '2026-01-01 10:00:00']);
        return $s;
    }

    /** A fixture player (removed in cleanup with every row the code under test wrote about them). */
    public function player(array $home, string $name = 'Player', array $over = []): int
    {
        $id = $this->fx->player($over + $home + [
            'persona' => "{$this->tag} $name", 'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0,
            'suspended' => 0, 'suspended_at' => null, 'suspension' => '', 'active' => 1, 'penalty_box' => 0, 'restricted' => 0,
        ]);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A live recommendation for $recipient by $author, of the side's kingdom award. */
    public function recommendation(array $side, int $recipient, int $author): int
    {
        return $this->fx->insert('recommendations', [
            'mundane_id' => $recipient, 'kingdomaward_id' => $side['kingdom_award'], 'award_id' => $this->awardId, 'rank' => 2,
            'recommended_by_id' => $author, 'date_recommended' => '2026-01-05', 'mask_giver' => 0, 'reason' => "{$this->tag} reason",
            'passed_to_local' => 0, 'monarchy_only' => 0,
        ]);
    }

    /**
     * A new object of one kind on side $label, for a write that consumes or changes its target (an archive, a revoke, a
     * dismissal), so the same request can be refused for strangers and then pass for the right caller without touching
     * the side's shared objects. `ork_category` and `adopted_ork_category` are Amtgard-wide (`ork`) categories, the only
     * ones a kingdom adopts. Removed in cleanup().
     */
    public function fresh(string $kind, string $label): int
    {
        $s = $this->sides[$label];
        $n = $this->tag . $label . ' ' . bin2hex(random_bytes(3));
        $category = fn (array $extra): int => $this->fx->insert('bonus_credit_category', $extra + [
            'scope_type' => 'kingdom', 'scope_id' => $s['kingdom'], 'name' => "$n Credit", 'default_credits' => 1, 'repeatable' => 1,
            'created_by' => $s['kingdomOfficer'], 'created_at' => '2026-01-01 10:00:00',
        ]);
        switch ($kind) {
            case 'recommendation':
                return $this->recommendation($s, $s['member'], $s['author']);
            case 'dismissed_recommendation':
                $id = $this->recommendation($s, $s['member'], $s['author']);
                $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = ?, deleted_by = ? WHERE recommendations_id = ?')->execute(['2026-02-01 10:00:00', $s['author'], $id]);
                return $id;
            case 'bonus_category':
                return $category([]);
            case 'archived_category':
                return $category(['archived_by' => $s['kingdomOfficer'], 'archived_at' => '2026-02-01 10:00:00']);
            case 'ork_category':
            case 'adopted_ork_category':
                $id = $category(['scope_type' => 'ork', 'scope_id' => 0, 'created_by' => $this->admin]);
                if ($kind === 'adopted_ork_category') {
                    $this->fx->insert('bonus_credit_adoption', ['category_id' => $id, 'kingdom_id' => $s['kingdom'], 'adopted_by' => $s['kingdomOfficer'], 'adopted_at' => '2026-01-01 10:00:00']);
                }
                return $id;
            case 'bonus_credit':
                return $this->fx->insert('bonus_credit', [
                    'mundane_id' => $s['member'], 'class_id' => 1, 'credits' => 1, 'credit_date' => '2026-03-01', 'category_id' => $s['bonus_category'],
                    'note' => '', 'granted_by' => $s['kingdomOfficer'], 'granted_at' => '2026-03-01 10:00:00',
                ]);
        }
        throw new InvalidArgumentException("no fresh $kind");
    }

    /**
     * A kingdom Q that keeps its recommendations private (`AwardRecsPublic` 0), with a park, a plain member, a recipient,
     * a kingdom award and one recommendation of the recipient by the member. Removed in cleanup().
     *
     * @return array{kingdom:int,park:int,member:int,recipient:int,kingdom_award:int,recommendation:int}
     */
    public function privateKingdom(): array
    {
        $t = $this->tag . 'Q';
        $q = ['kingdom' => $this->fx->insert('kingdom', ['name' => "$t Kingdom", 'abbreviation' => 'HQ', 'parent_kingdom_id' => 0, 'active' => 'Active'])];
        $this->makeRecommendationsPrivate($q['kingdom']);
        $q['park'] = $this->fx->insert('park', ['kingdom_id' => $q['kingdom'], 'name' => "$t Park", 'abbreviation' => 'HQ', 'active' => 'Active']);
        $home = ['kingdom_id' => $q['kingdom'], 'park_id' => $q['park']];
        $q['member'] = $this->player($home, 'Qmember');
        $q['recipient'] = $this->player($home, 'Qrecipient');
        $q['kingdom_award'] = $this->fx->insert('kingdomaward', ['kingdom_id' => $q['kingdom'], 'award_id' => $this->awardId, 'name' => "$t Rose", 'is_ladder' => 1, 'is_title' => 0, 'reign_limit' => 0, 'month_limit' => 0, 'title_class' => 0]);
        $q['recommendation'] = $this->recommendation($q, $q['recipient'], $q['member']);
        return $q;
    }

    /** Keeps a kingdom's recommendations private (`AwardRecsPublic` 0); the row goes with the fixture. */
    public function makeRecommendationsPrivate(int $kingdom): void
    {
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $kingdom, 'key' => 'AwardRecsPublic', 'value' => json_encode('0'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
    }

    public function row(string $table, string $pk, int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE `' . $pk . '` = ?');
        $st->execute([$id]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array<string,string> table => "count:checksum" of every row the fixture's scopes reach */
    public function fingerprint(): array
    {
        $ids = $this->scopeIds();
        $out = [];
        foreach (self::FINGERPRINT as $table => $where) {
            $cols = $this->columns($table);
            $sql = 'SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS(\'|\', `' . implode('`,`', $cols) . '`))), 0) FROM ' . DB_PREFIX . $table
                . ' WHERE ' . strtr(str_replace('ork_', DB_PREFIX, $where), $ids);
            $r = $this->pdo->query($sql)->fetch(PDO::FETCH_NUM);
            $out[$table] = $r[0] . ':' . $r[1];
        }
        return $out;
    }

    /** @return array<string,string> placeholder => comma list of int ids */
    private function scopeIds(): array
    {
        $by = fn (array $names): string => implode(',', array_map('intval', array_merge(...array_map(
            fn (array $s): array => array_values(array_intersect_key($s, array_flip($names))),
            array_values($this->sides)
        ))));
        return [
            ':kingdoms' => $by(['kingdom']),
            ':parks' => $by(['park', 'park2']),
            ':players' => implode(',', array_map('intval', $this->players)),
            ':units' => $by(['unit', 'unit2']),
            ':events' => $by(['event', 'draft_event']),
            ':courts' => $by(['court']),
            ':surveys' => $by(['survey']),
            ':recs' => $by(['recommendation']),
        ];
    }

    /** @var array<string,list<string>> */
    private array $columnCache = [];

    /** @return list<string> */
    private function columns(string $table): array
    {
        if (!isset($this->columnCache[$table])) {
            $st = $this->pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position');
            $st->execute([DB_PREFIX . $table]);
            $this->columnCache[$table] = $st->fetchAll(PDO::FETCH_COLUMN, 0);
        }
        return $this->columnCache[$table];
    }

    public function cleanup(): void
    {
        $ids = $this->scopeIds();
        if ($this->players !== []) {
            $p = DB_PREFIX;
            $in = $ids[':players'];
            // Rows the code under test may have written about the fixture's own players and scopes.
            foreach ([
                "DELETE FROM {$p}recommendation_seconds WHERE supporter_mundane_id IN ($in) OR recommendations_id IN (SELECT recommendations_id FROM {$p}recommendations WHERE mundane_id IN ($in) OR recommended_by_id IN ($in))",
                "DELETE FROM {$p}recommendations WHERE mundane_id IN ($in) OR recommended_by_id IN ($in)",
                "DELETE FROM {$p}awards WHERE mundane_id IN ($in) OR stripped_from IN ($in)",
                "DELETE FROM {$p}notification WHERE mundane_id IN ($in)",
                "DELETE FROM {$p}attendance WHERE mundane_id IN ($in)",
                "DELETE FROM {$p}danger_audit WHERE entity = 'Player' AND entity_id IN ($in)",
                // Phase 3 writes (bonus credits, self-registration links) the API made in the fixture's scopes.
                "DELETE FROM {$p}bonus_credit WHERE mundane_id IN ($in)",
                "DELETE FROM {$p}bonus_credit_granter WHERE mundane_id IN ($in) OR kingdom_id IN ({$ids[':kingdoms']})",
                "DELETE FROM {$p}bonus_credit_adoption WHERE kingdom_id IN ({$ids[':kingdoms']})",
                "DELETE FROM {$p}bonus_credit_kingdom_setting WHERE kingdom_id IN ({$ids[':kingdoms']})",
                "DELETE FROM {$p}bonus_credit WHERE category_id IN (SELECT category_id FROM {$p}bonus_credit_category WHERE scope_type = 'kingdom' AND scope_id IN ({$ids[':kingdoms']}))",
                "DELETE FROM {$p}bonus_credit_category WHERE scope_type = 'kingdom' AND scope_id IN ({$ids[':kingdoms']})",
                "DELETE FROM {$p}selfreg_link WHERE park_id IN ({$ids[':parks']})",
            ] as $sql) {
                $this->pdo->exec($sql);
            }
        }
        $this->fx->cleanup();
        $this->players = [];
        $this->sides = [];
    }
}

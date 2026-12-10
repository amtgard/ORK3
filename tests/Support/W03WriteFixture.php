<?php

declare(strict_types=1);

/**
 * W-03 (player award writes) fixture: a kingdom with a principality, a far kingdom, their parks, the players every
 * policy tier needs, kingdom awards inside and outside the recipient's kingdom family, and helpers for awards,
 * recommendations and court lines. Every row it or the code under test writes for its players is removed in cleanup(),
 * scoped to the fixture's own ids (parallel worktrees share the sandbox database).
 */
final class W03WriteFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    public int $kingdom;
    public int $principality;
    public int $farKingdom;
    public int $park;
    public int $princePark;
    public int $farPark;
    public int $target;      // home park $park
    public int $giver;       // home park $park
    public int $officer;     // create over $park
    public int $editOfficer; // edit (not create) over $park
    public int $kingdomOfficer; // create over $kingdom
    public int $farOfficer;  // create over $farPark
    public int $admin;       // global admin, no scoped grant
    public int $plain;
    public int $legend;      // a Legend of $park
    public int $ladder;      // kingdomaward: a ladder award of $kingdom
    public int $custom;      // kingdomaward: a repeatable award (neither ladder nor title) of $kingdom
    public int $princeAward; // kingdomaward of $principality (same family)
    public int $farAward;    // kingdomaward of $farKingdom (another family)
    public int $roseAwardId;
    /** @var list<int> */
    private array $players = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = $tag = bin2hex(random_bytes(3));
        $this->pdo->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', '')");
        $k = fn (string $name, int $parent): int => $this->fx->insert('kingdom', ['name' => $name, 'abbreviation' => 'W3', 'parent_kingdom_id' => $parent, 'active' => 'Active']);
        $this->kingdom = $k("W03K$tag", 0);
        $this->principality = $k("W03P$tag", $this->kingdom);
        $this->farKingdom = $k("W03F$tag", 0);
        $p = fn (int $kingdom, string $name): int => $this->fx->insert('park', ['kingdom_id' => $kingdom, 'name' => $name, 'abbreviation' => 'W3', 'active' => 'Active']);
        $this->park = $p($this->kingdom, "W03park$tag");
        $this->princePark = $p($this->principality, "W03ppark$tag");
        $this->farPark = $p($this->farKingdom, "W03fpark$tag");

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $this->target = $this->player(['persona' => "W03Target$tag"] + $home);
        $this->giver = $this->player(['persona' => "W03Giver$tag"] + $home);
        $this->officer = $this->player(['persona' => "W03Officer$tag"] + $home);
        $this->editOfficer = $this->player($home);
        $this->kingdomOfficer = $this->player($home);
        $this->farOfficer = $this->player($far);
        $this->admin = $this->player($far);
        $this->plain = $this->player($home);
        $this->legend = $this->player(['is_legend' => 1, 'legend_year' => 2020] + $home);
        $this->grant($this->officer, ['park_id' => $this->park], 'create');
        $this->grant($this->editOfficer, ['park_id' => $this->park], 'edit');
        $this->grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'create');
        $this->grant($this->farOfficer, ['park_id' => $this->farPark], 'create');
        $this->grant($this->admin, [], 'admin');

        $this->roseAwardId = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
        $customId = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE is_ladder = 0 AND is_title = 0 AND officer_role = 'none' AND (peerage = '' OR peerage = 'None') ORDER BY award_id LIMIT 1")->fetchColumn();
        $ka = fn (int $kingdom, int $award, string $name, int $ladder = 0): int => $this->fx->insert('kingdomaward', ['kingdom_id' => $kingdom, 'award_id' => $award, 'name' => $name, 'is_ladder' => $ladder, 'is_title' => 0]);
        $this->ladder = $ka($this->kingdom, $this->roseAwardId, "W03Rose$tag", 1);
        $this->custom = $ka($this->kingdom, $customId, "W03Custom$tag");
        $this->princeAward = $ka($this->principality, $this->roseAwardId, "W03PRose$tag", 1);
        $this->farAward = $ka($this->farKingdom, $this->roseAwardId, "W03FRose$tag", 1);
    }

    /** A fixture player (removed in cleanup together with every award, recommendation and notification about them). */
    public function player(array $over = []): int
    {
        $id = $this->fx->player($over + ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '']);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** An award row held by $player (or, revoked, stripped from them). */
    public function award(int $player, int $kingdomAward, string $date, int $rank, array $extra = []): int
    {
        return $this->fx->insert('awards', $extra + [
            'mundane_id' => $player, 'kingdomaward_id' => $kingdomAward, 'award_id' => $this->roseAwardId, 'rank' => $rank, 'date' => $date,
            'given_by_id' => $this->giver, 'by_whom_id' => $this->officer, 'note' => '', 'at_park_id' => $this->park,
            'at_kingdom_id' => $this->kingdom, 'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2025-01-10 10:00:00',
            'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0,
        ]);
    }

    public function recommendation(int $recipient, int $kingdomAward, int $rank, int $by, array $extra = []): int
    {
        return $this->fx->insert('recommendations', $extra + [
            'mundane_id' => $recipient, 'kingdomaward_id' => $kingdomAward, 'award_id' => $this->roseAwardId, 'rank' => $rank,
            'recommended_by_id' => $by, 'date_recommended' => '2026-01-05', 'mask_giver' => 0, 'reason' => "W03 reason {$this->tag}",
            'passed_to_local' => 0, 'monarchy_only' => 0,
        ]);
    }

    /** A court of the home park with one line; returns [court_id, court_award_id]. */
    public function courtLine(int $recipient, int $kingdomAward, int $rank, int $recId, string $courtStatus = 'published', string $lineStatus = 'planned'): array
    {
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'name' => "W03Court{$this->tag}", 'court_date' => '2026-12-12', 'status' => $courtStatus, 'mode' => 'plan', 'created_by' => $this->officer]);
        $line = $this->fx->insert('court_award', ['court_id' => $court, 'mundane_id' => $recipient, 'kingdomaward_id' => $kingdomAward, 'rank' => $rank, 'recommendations_id' => $recId, 'status' => $lineStatus, 'sort_order' => 1, 'row_version' => 1]);
        return [$court, $line];
    }

    /** Awards held by or stripped from the player, oldest id first. */
    public function awardsOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ? OR stripped_from = ? ORDER BY awards_id');
        $st->execute([$player, $player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function row(string $table, string $pk, int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE `' . $pk . '` = ?');
        $st->execute([$id]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    public function cleanup(): void
    {
        if ($this->players !== []) {
            $in = implode(',', array_map('intval', $this->players));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in) OR stripped_from IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "recommendation_seconds WHERE recommendations_id IN (SELECT recommendations_id FROM " . DB_PREFIX . "recommendations WHERE mundane_id IN ($in))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ($in)");
            // the domain's DangerAudit rows for these players (AddAward, UpdateAward, RemoveAward, ...; wave 3A review minor 1)
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($in)");
        }
        $this->fx->cleanup();
        $this->players = [];
    }
}

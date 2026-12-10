<?php

declare(strict_types=1);

/**
 * W-15 (recommendation writes) fixture. A public kingdom K with a principality P, a private kingdom Q (AwardRecsPublic
 * 0) and a far kingdom F, a park in each; the players every policy tier needs; ladder and repeatable kingdom awards
 * inside and outside each family; a Monarch and a Regent seated in K and its park (so a snooze can lift). Every row it
 * or the code under test writes for its players (recommendations, seconds, notifications, awards, the domain's
 * DangerAudit rows) is removed in cleanup(), scoped to the fixture's own ids: parallel worktrees share the database.
 */
final class W15WriteFixture
{
    public ApiFactsFixture $fx;
    public string $tag;
    public int $kingdom;
    public int $principality;
    public int $privKingdom;
    public int $farKingdom;
    public int $park;
    public int $park2;          // a second park of $kingdom
    public int $princePark;
    public int $privPark;
    public int $farPark;
    public int $recipient;      // home $park
    public int $recipient2;     // home $park2
    public int $author;         // home $park
    public int $author2;        // home $park
    public int $plain;          // home $park, no grant
    public int $parkOfficer;    // create over $park
    public int $parkEditOfficer; // edit over $park
    public int $park2Officer;   // create over $park2
    public int $kingdomOfficer; // create over $kingdom
    public int $princeRecipient; // home $princePark
    public int $princeOfficer;  // create over $principality
    public int $privRecipient;  // home $privPark
    public int $privAuthor;     // home $privPark
    public int $privOfficer;    // create over $privKingdom
    public int $farOfficer;     // create over $farKingdom
    public int $farPlayer;      // home $farPark
    public int $legend;         // a Legend of $park
    public int $admin;          // global admin, no scoped grant
    public int $monarch;        // seated Monarch of $kingdom and of $park
    public int $ladder;         // kingdomaward of $kingdom: Order of the Rose (ladder, top rank 10)
    public int $custom;         // kingdomaward of $kingdom: a repeatable award (no ranks)
    public int $princeAward;    // kingdomaward of $principality (same family as $kingdom)
    public int $sibling;        // a second principality of $kingdom
    public int $siblingAward;   // kingdomaward of $sibling
    public int $privAward;      // kingdomaward of $privKingdom
    public int $farAward;       // kingdomaward of $farKingdom
    public int $roseAwardId;
    public int $customAwardId;
    /** @var list<int> */
    private array $players = [];
    /** @var list<string> */
    private array $idempotency = [];

    public function __construct(private readonly PDO $pdo)
    {
        $this->fx = new ApiFactsFixture($pdo);
        $this->tag = $tag = bin2hex(random_bytes(3));
        $k = fn (string $name, int $parent): int => $this->fx->insert('kingdom', ['name' => $name, 'abbreviation' => 'W5', 'parent_kingdom_id' => $parent, 'active' => 'Active']);
        $this->kingdom = $k("W15K$tag", 0);
        $this->principality = $k("W15P$tag", $this->kingdom);
        $this->sibling = $k("W15S$tag", $this->kingdom);
        $this->privKingdom = $k("W15Q$tag", 0);
        $this->farKingdom = $k("W15F$tag", 0);
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $this->privKingdom, 'key' => 'AwardRecsPublic', 'value' => json_encode('0'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
        $p = fn (int $kingdom, string $name): int => $this->fx->insert('park', ['kingdom_id' => $kingdom, 'name' => $name, 'abbreviation' => 'W5', 'active' => 'Active']);
        $this->park = $p($this->kingdom, "W15park$tag");
        $this->park2 = $p($this->kingdom, "W15park2$tag");
        $this->princePark = $p($this->principality, "W15ppark$tag");
        $this->privPark = $p($this->privKingdom, "W15qpark$tag");
        $this->farPark = $p($this->farKingdom, "W15fpark$tag");

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $this->recipient = $this->player(['persona' => "W15Recipient$tag"] + $home);
        $this->recipient2 = $this->player(['persona' => "W15Recipient2$tag", 'kingdom_id' => $this->kingdom, 'park_id' => $this->park2]);
        $this->author = $this->player(['persona' => "W15Author$tag"] + $home);
        $this->author2 = $this->player(['persona' => "W15Author2$tag"] + $home);
        $this->plain = $this->player(['persona' => "W15Plain$tag"] + $home);
        $this->parkOfficer = $this->player(['persona' => "W15ParkOfficer$tag"] + $home);
        $this->parkEditOfficer = $this->player($home);
        $this->park2Officer = $this->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park2]);
        $this->kingdomOfficer = $this->player($home);
        $this->princeRecipient = $this->player(['persona' => "W15Prince$tag", 'kingdom_id' => $this->principality, 'park_id' => $this->princePark]);
        $this->princeOfficer = $this->player(['kingdom_id' => $this->principality, 'park_id' => $this->princePark]);
        $priv = ['kingdom_id' => $this->privKingdom, 'park_id' => $this->privPark];
        $this->privRecipient = $this->player(['persona' => "W15PrivRecipient$tag"] + $priv);
        $this->privAuthor = $this->player($priv);
        $this->privOfficer = $this->player($priv);
        $this->farOfficer = $this->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->farPlayer = $this->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->legend = $this->player(['is_legend' => 1, 'legend_year' => 2020] + $home);
        $this->admin = $this->player(['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark]);
        $this->monarch = $this->player($home);
        $this->grant($this->parkOfficer, ['park_id' => $this->park], 'create');
        $this->grant($this->parkEditOfficer, ['park_id' => $this->park], 'edit');
        $this->grant($this->park2Officer, ['park_id' => $this->park2], 'create');
        $this->grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'create');
        $this->grant($this->princeOfficer, ['kingdom_id' => $this->principality], 'create');
        $this->grant($this->privOfficer, ['kingdom_id' => $this->privKingdom], 'create');
        $this->grant($this->farOfficer, ['kingdom_id' => $this->farKingdom], 'create');
        $this->grant($this->admin, [], 'admin');
        foreach ([[$this->kingdom, 0], [$this->kingdom, $this->park]] as [$kid, $pid]) {
            $this->fx->insert('officer', ['kingdom_id' => $kid, 'park_id' => $pid, 'mundane_id' => $this->monarch, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        }

        $this->roseAwardId = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
        $this->customAwardId = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE is_ladder = 0 AND is_title = 0 AND officer_role = 'none' AND (peerage = '' OR peerage = 'None') ORDER BY award_id LIMIT 1")->fetchColumn();
        $ka = fn (int $kingdom, int $award, string $name, int $ladder): int => $this->fx->insert('kingdomaward', ['kingdom_id' => $kingdom, 'award_id' => $award, 'name' => $name, 'is_ladder' => $ladder, 'is_title' => 0, 'reign_limit' => 0, 'month_limit' => 0, 'title_class' => 0]);
        $this->ladder = $ka($this->kingdom, $this->roseAwardId, "W15Rose$tag", 1);
        $this->custom = $ka($this->kingdom, $this->customAwardId, "W15Custom$tag", 0);
        $this->princeAward = $ka($this->principality, $this->roseAwardId, "W15PRose$tag", 1);
        $this->siblingAward = $ka($this->sibling, $this->roseAwardId, "W15SRose$tag", 1);
        $this->privAward = $ka($this->privKingdom, $this->roseAwardId, "W15QRose$tag", 1);
        $this->farAward = $ka($this->farKingdom, $this->roseAwardId, "W15FRose$tag", 1);
    }

    /** A fixture player (removed in cleanup together with every recommendation, second, award and notification about them). */
    public function player(array $over = []): int
    {
        $id = $this->fx->player($over + [
            'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended' => 0,
            'suspended_at' => null, 'suspension' => '', 'active' => 1, 'penalty_box' => 0, 'restricted' => 0,
        ]);
        $this->players[] = $id;
        return $id;
    }

    public function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', $scope + ['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
    }

    /** A live recommendation (removed in cleanup with its recipient). */
    public function recommendation(int $recipient, int $kingdomAward, int $rank, int $by, array $extra = []): int
    {
        $award = $kingdomAward === $this->custom ? $this->customAwardId : $this->roseAwardId;
        return $this->fx->insert('recommendations', $extra + [
            'mundane_id' => $recipient, 'kingdomaward_id' => $kingdomAward, 'award_id' => $award, 'rank' => $rank,
            'recommended_by_id' => $by, 'date_recommended' => '2026-01-05', 'mask_giver' => 0, 'reason' => "W15 reason {$this->tag}",
            'passed_to_local' => 0, 'monarchy_only' => 0,
        ]);
    }

    public function second(int $rec, int $supporter, string $notes = 'seconded'): int
    {
        return $this->fx->insert('recommendation_seconds', ['recommendations_id' => $rec, 'supporter_mundane_id' => $supporter, 'notes' => $notes, 'created_at' => '2026-01-06 12:00:00']);
    }

    /** An award held by $player. */
    public function award(int $player, int $kingdomAward, int $rank, array $extra = []): int
    {
        return $this->fx->insert('awards', $extra + [
            'mundane_id' => $player, 'kingdomaward_id' => $kingdomAward, 'award_id' => $this->roseAwardId, 'rank' => $rank, 'date' => '2026-02-01',
            'given_by_id' => $this->parkOfficer, 'by_whom_id' => $this->parkOfficer, 'note' => '', 'at_park_id' => $this->park,
            'at_kingdom_id' => $this->kingdom, 'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2026-02-01 10:00:00',
            'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0,
        ]);
    }

    public function row(string $table, string $pk, int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . $table . ' WHERE `' . $pk . '` = ?');
        $st->execute([$id]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    public function rec(int $id): array
    {
        return $this->row('recommendations', 'recommendations_id', $id);
    }

    /** Recommendations about the fixture's own players, by recipient. @return list<array> */
    public function recsAbout(int $recipient): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'recommendations WHERE mundane_id = ? ORDER BY recommendations_id');
        $st->execute([$recipient]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Seconds on one recommendation. @return list<array> */
    public function secondsOn(int $rec): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'recommendation_seconds WHERE recommendations_id = ? ORDER BY recommendation_seconds_id');
        $st->execute([$rec]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** "Granted" notifications to one player. */
    public function grantedNotices(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = ? AND type LIKE '%granted%'");
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    /** An Idempotency-Key a test sends; its stored record is removed in cleanup. */
    public function idempotencyKey(): string
    {
        return $this->idempotency[] = 'w15-' . bin2hex(random_bytes(8));
    }

    public function cleanup(): void
    {
        foreach ($this->idempotency as $key) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $key)]);
        }
        $this->idempotency = [];
        if ($this->players !== []) {
            $in = implode(',', array_map('intval', $this->players));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "recommendation_seconds WHERE supporter_mundane_id IN ($in) OR recommendations_id IN (SELECT recommendations_id FROM " . DB_PREFIX . "recommendations WHERE mundane_id IN ($in) OR recommended_by_id IN ($in))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "recommendations WHERE mundane_id IN ($in) OR recommended_by_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($in)");
        }
        $this->fx->cleanup();
        $this->players = [];
    }
}

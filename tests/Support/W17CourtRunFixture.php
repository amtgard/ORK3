<?php

declare(strict_types=1);

require_once __DIR__ . '/W16CourtsWriteFixture.php';

/**
 * The run-of-court world (W-17): the W-16 court world ($w, unchanged) plus
 *
 *   $monarch      a player of $w->kingdom seated as the kingdom's Monarch (the court's default giver)
 *   $farRecipient a player homed in the far kingdom, outside the kingdom officer's authority
 *   $ladderKa     a kingdom award of $w->kingdom whose base award is a ladder award (Order of the Rose)
 *   and CREATE grants for $w->officer (kingdom) and $w->parkOfficer (park): granting awards needs create over the recipient's park, and
 *   passing a recommendation down needs kingdom create; $w->recorder keeps kingdom edit only
 *
 * Every award, notification and DangerAudit row the routes write for the world's players is removed by cleanup(), by fixture player
 * ids, before the W-16 world's own cleanup; never by a whole-table count.
 */
final class W17CourtRunFixture
{
    public W16CourtsWriteFixture $w;
    public int $monarch;
    public int $farRecipient;
    public int $ladderKa;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->w = new W16CourtsWriteFixture($fx, $pdo);
        $w = $this->w;
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->monarch = $fx->player(['persona' => "{$w->tag} Monarch", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park] + $plain);
        $this->farRecipient = $fx->player(['persona' => "{$w->tag} FarRecipient", 'kingdom_id' => $w->farKingdom, 'park_id' => $w->farPark] + $plain);
        $fx->insert('officer', ['kingdom_id' => $w->kingdom, 'park_id' => 0, 'mundane_id' => $this->monarch, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        $fx->insert('authorization', ['mundane_id' => $w->officer, 'kingdom_id' => $w->kingdom, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $fx->insert('authorization', ['mundane_id' => $w->parkOfficer, 'kingdom_id' => 0, 'park_id' => $w->park, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);
        $ladder = (int) $pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE is_ladder = 1 ORDER BY award_id LIMIT 1')->fetchColumn();
        $this->ladderKa = $fx->insert('kingdomaward', ['kingdom_id' => $w->kingdom, 'award_id' => $ladder, 'name' => "{$w->tag} Rose"]);
    }

    /** A line of $court for $recipient (default the world's recipient) in any state; $v overrides columns. */
    public function line(int $court, array $v = []): int
    {
        return $this->w->makeLine($court, (int) ($v['kingdomaward_id'] ?? $this->w->ka), (int) ($v['sort_order'] ?? 50), $v);
    }

    /** A staged line ready to commit: given by the Monarch, rank $rank. */
    public function staged(int $court, array $v = []): int
    {
        return $this->line($court, $v + ['status' => 'staged', 'given_by_mundane_id' => $this->monarch, 'rank' => 1, 'row_version' => 1]);
    }

    /** A recommendation of $ka for $who, rank $rank; returns its id. */
    public function rec(int $who, int $ka, int $rank, string $reason = 'Deserves it', int $hidden = 0, string $date = '2026-01-01'): int
    {
        return $this->fx->insert('recommendations', [
            'mundane_id' => $who, 'kingdomaward_id' => $ka, 'rank' => $rank, 'reason' => $reason, 'monarchy_only' => $hidden,
            'recommended_by_id' => $this->w->maker, 'mask_giver' => 0, 'date_recommended' => $date,
        ]);
    }

    /** Makes the world's kingdom keep its recommendations private (`AwardRecsPublic` 0); the row goes with the fixture. */
    public function makeRecsPrivate(): void
    {
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $this->w->kingdom, 'key' => 'AwardRecsPublic', 'value' => json_encode('0'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
    }

    /** @return list<array<string,mixed>> the live (not revoked) awards of a player, by id */
    public function awardsOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ? AND (revoked = 0 OR revoked IS NULL) ORDER BY awards_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'recommendations WHERE recommendations_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<int> */
    public function players(): array
    {
        return array_merge($this->w->players(), [$this->monarch, $this->farRecipient]);
    }

    /** A snapshot of the W-16 world plus every award and recommendation of its players (proves a refused write changed nothing). */
    public function snapshot(): array
    {
        $in = implode(',', $this->players());
        return [
            $this->w->snapshot(),
            $this->pdo->query('SELECT awards_id, mundane_id, kingdomaward_id, rank, date FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in) ORDER BY awards_id")->fetchAll(PDO::FETCH_ASSOC),
            $this->pdo->query('SELECT recommendations_id, deleted_by, passed_to_local FROM ' . DB_PREFIX . "recommendations WHERE mundane_id IN ($in) ORDER BY recommendations_id")->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function cleanup(): void
    {
        $in = implode(',', $this->players());
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "awards WHERE mundane_id IN ($in) OR stripped_from IN ($in)");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "recommendation_seconds WHERE recommendations_id IN (SELECT recommendations_id FROM " . DB_PREFIX . "recommendations WHERE mundane_id IN ($in))");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "notification WHERE mundane_id IN ($in)");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($in)");
        $this->w->cleanup();
    }
}

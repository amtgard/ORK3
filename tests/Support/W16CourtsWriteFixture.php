<?php

declare(strict_types=1);

/**
 * The court write world (W-16), seeded through ApiFactsFixture and removed by cleanup():
 *
 *   kingdom $kingdom with park $park; a second kingdom $farKingdom with park $farPark
 *   players: $officer (kingdom edit), $parkOfficer (park edit on $park), $recorder (kingdom edit; a valid recorder), $farOfficer (far
 *            kingdom edit), $stranger (no authority), $recipient and $maker (plain players of $kingdom), $legend (a Legend)
 *   kingdom awards: $ka (kingdom), $farKa (far kingdom)
 *   events: $occ (an occurrence of a kingdom event), $farOcc (of a far-kingdom event)
 *   courts: $court (published, kingdom, with $line1 rv 4 planned, $line2 rv 7 announced, $note1, $artisan1 on $line1),
 *           $draft (draft, kingdom), $done (complete, with $doneLine given, $doneNote, $doneArtisan),
 *           $parkCourt (published, a court of $park), $far (far kingdom, with $farLine, $farNote, $farArtisan)
 *   recommendations: $rec (public, about $recipient, reason "Served well"), $hiddenRec (kingdom-level Monarchy Only, about $recipient, reason
 *           "SECRET<tag>"), $otherRec (about $stranger)
 *
 * Rows the routes create are removed by cleanup() by fixture scope ids, never by a whole-table count.
 */
final class W16CourtsWriteFixture
{
    public string $tag;
    public int $kingdom;
    public int $park;
    public int $farKingdom;
    public int $farPark;
    public int $officer;
    public int $parkOfficer;
    public int $recorder;
    public int $farOfficer;
    public int $stranger;
    public int $recipient;
    public int $maker;
    public int $legend;
    public int $ka;
    public int $farKa;
    public int $occ;
    public int $farOcc;
    public int $court;
    public int $draft;
    public int $done;
    public int $far;
    public int $parkCourt;
    public int $rec;
    public int $hiddenRec;
    public int $otherRec;
    public int $deletedRec;
    public int $line1;
    public int $line2;
    public int $doneLine;
    public int $farLine;
    public int $note1;
    public int $doneNote;
    public int $farNote;
    public int $artisan1;
    public int $doneArtisan;
    public int $farArtisan;

    public function __construct(public readonly ApiFactsFixture $fx, private readonly PDO $pdo)
    {
        $this->tag = 'W16' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->kingdom = $fx->insert('kingdom', ['name' => "{$t}K", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$t}Park", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->farKingdom = $fx->insert('kingdom', ['name' => "{$t}Far", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "{$t}FarPark", 'abbreviation' => 'FP', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain;
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain;
        $this->officer = $fx->player(['persona' => "{$t} Officer"] + $home);
        $this->parkOfficer = $fx->player(['persona' => "{$t} ParkOfficer"] + $home);
        $this->recorder = $fx->player(['persona' => "{$t} Scribe"] + $home);
        $this->farOfficer = $fx->player(['persona' => "{$t} FarOfficer"] + $far);
        $this->stranger = $fx->player(['persona' => "{$t} Stranger"] + $far);
        $this->recipient = $fx->player(['persona' => "{$t} Recipient"] + $home);
        $this->maker = $fx->player(['persona' => "{$t} Maker"] + $home);
        $this->legend = $fx->player(['persona' => "{$t} Legend", 'is_legend' => 1, 'legend_year' => 2001] + $home);

        $grant = fn (int $p, array $scope) => $fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $grant($this->officer, ['kingdom_id' => $this->kingdom]);
        $grant($this->recorder, ['kingdom_id' => $this->kingdom]);
        $grant($this->parkOfficer, ['park_id' => $this->park]);
        $grant($this->farOfficer, ['kingdom_id' => $this->farKingdom]);

        $awardId = (int) $pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'award ORDER BY award_id LIMIT 1')->fetchColumn();
        $this->ka = $fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $awardId, 'name' => "{$t} Griffin"]);
        $this->farKa = $fx->insert('kingdomaward', ['kingdom_id' => $this->farKingdom, 'award_id' => $awardId, 'name' => "{$t} Far Griffin"]);

        $this->occ = $this->occurrence($this->kingdom, "{$t} Event");
        $this->farOcc = $this->occurrence($this->farKingdom, "{$t} Far Event");

        $this->court = $this->makeCourt($this->kingdom, ['name' => "{$t} Crown", 'court_date' => '2030-05-06', 'status' => 'published', 'mode' => 'plan']);
        $this->draft = $this->makeCourt($this->kingdom, ['name' => "{$t} Draft", 'status' => 'draft']);
        $this->done = $this->makeCourt($this->kingdom, ['name' => "{$t} Done", 'court_date' => '2030-01-01', 'status' => 'complete']);
        $this->far = $this->makeCourt($this->farKingdom, ['name' => "{$t} Far Court", 'status' => 'published']);
        $this->parkCourt = $this->makeCourt($this->kingdom, ['name' => "{$t} Park Court", 'status' => 'published'], $this->park);

        $rec = fn (int $who, string $reason, int $hidden) => $fx->insert('recommendations', [
            'mundane_id' => $who, 'kingdomaward_id' => $this->ka, 'reason' => $reason, 'monarchy_only' => $hidden,
            'recommended_by_id' => $this->maker, 'mask_giver' => 0,
        ]);
        $this->rec = $rec($this->recipient, 'Served well', 0);
        $this->hiddenRec = $rec($this->recipient, "SECRET{$t}", 2); // 2 = kingdom-level Monarchy Only
        $this->otherRec = $rec($this->stranger, 'Other player', 0);
        $this->deletedRec = $rec($this->recipient, "GONE{$t}", 0);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'recommendations SET deleted_at = NOW(), deleted_by = ? WHERE recommendations_id = ?')->execute([$this->officer, $this->deletedRec]);

        $this->line1 = $this->makeLine($this->court, $this->ka, 10, ['row_version' => 4, 'rank' => 2, 'public_comment' => 'For service.']);
        $this->line2 = $this->makeLine($this->court, $this->ka, 20, ['row_version' => 7, 'status' => 'announced']);
        $this->doneLine = $this->makeLine($this->done, $this->ka, 10, ['status' => 'given', 'row_version' => 2]);
        $this->farLine = $this->makeLine($this->far, $this->farKa, 10, ['row_version' => 1]);
        $this->note1 = $fx->insert('court_note', ['court_id' => $this->court, 'title' => 'Opening', 'details' => 'Welcome', 'sort_order' => 5, 'row_version' => 1]);
        $this->doneNote = $fx->insert('court_note', ['court_id' => $this->done, 'title' => 'Closing', 'details' => '', 'sort_order' => 50, 'row_version' => 1]);
        $this->farNote = $fx->insert('court_note', ['court_id' => $this->far, 'title' => 'Far note', 'details' => '', 'sort_order' => 5, 'row_version' => 1]);
        $this->artisan1 = $fx->insert('court_award_artisan', ['court_award_id' => $this->line1, 'mundane_id' => $this->maker, 'contribution' => 'Calligraphy']);
        $this->doneArtisan = $fx->insert('court_award_artisan', ['court_award_id' => $this->doneLine, 'mundane_id' => $this->maker, 'contribution' => 'Binding']);
        $this->farArtisan = $fx->insert('court_award_artisan', ['court_award_id' => $this->farLine, 'mundane_id' => $this->stranger, 'contribution' => 'Far']);
    }

    /** An event of the kingdom with one occurrence; returns the occurrence id (event_calendardetail_id). */
    public function occurrence(int $kingdom, string $name): int
    {
        $event = $this->fx->insert('event', ['kingdom_id' => $kingdom, 'park_id' => 0, 'name' => $name, 'status' => 'published']);
        return $this->fx->insert('event_calendardetail', ['event_id' => $event, 'event_start' => '2030-05-06 10:00:00', 'event_end' => '2030-05-06 18:00:00']);
    }

    public function makeCourt(int $kingdom, array $v = [], int $park = 0): int
    {
        return $this->fx->insert('court', $v + ['kingdom_id' => $kingdom, 'park_id' => $park, 'status' => 'published', 'mode' => 'run', 'created_by' => $this->officer]);
    }

    public function makeLine(int $court, int $ka, int $order, array $v = []): int
    {
        return $this->fx->insert('court_award', $v + [
            'court_id' => $court, 'mundane_id' => $this->recipient, 'kingdomaward_id' => $ka, 'sort_order' => $order, 'status' => 'planned',
            'row_version' => 4, 'public_comment' => '', 'notes' => '',
        ]);
    }

    /** @return list<int> every player of the world */
    public function players(): array
    {
        return [$this->officer, $this->parkOfficer, $this->recorder, $this->farOfficer, $this->stranger, $this->recipient, $this->maker, $this->legend];
    }

    /** @return list<int> every court (seeded or created through a route) under the fixture's kingdoms */
    public function courtIds(): array
    {
        $in = $this->kingdom . ',' . $this->farKingdom;
        return array_map('intval', $this->pdo->query('SELECT court_id FROM ' . DB_PREFIX . "court WHERE kingdom_id IN ($in) ORDER BY court_id")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** One court row, or null. */
    public function courtRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court WHERE court_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function lineRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_award WHERE court_award_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function noteRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_note WHERE court_note_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function artisanRow(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_award_artisan WHERE court_award_artisan_id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @return list<array<string,mixed>> the lines of one court, by id */
    public function lines(int $court): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_award WHERE court_id = ? ORDER BY court_award_id');
        $st->execute([$court]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> the notes of one court, by id */
    public function notes(int $court): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'court_note WHERE court_id = ? ORDER BY court_note_id');
        $st->execute([$court]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A snapshot of every fixture court, line, note and artisan, to prove a refused write changed nothing. */
    public function snapshot(): array
    {
        $ids = $this->courtIds() ?: [0];
        $in = implode(',', $ids);
        $q = fn (string $sql): array => $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return [
            $q('SELECT court_id, name, court_date, status, mode, event_calendardetail_id, recorder_mundane_id, last_printed_at FROM ' . DB_PREFIX . "court WHERE court_id IN ($in) ORDER BY court_id"),
            $q('SELECT court_award_id, court_id, mundane_id, rank, sort_order, status, notes, public_comment, row_version, scroll_status, regalia_status FROM ' . DB_PREFIX . "court_award WHERE court_id IN ($in) ORDER BY court_award_id"),
            $q('SELECT court_note_id, title, details, sort_order, row_version FROM ' . DB_PREFIX . "court_note WHERE court_id IN ($in) ORDER BY court_note_id"),
            $q('SELECT court_award_artisan_id, court_award_id, mundane_id, contribution FROM ' . DB_PREFIX . 'court_award_artisan WHERE court_award_id IN (SELECT court_award_id FROM ' . DB_PREFIX . "court_award WHERE court_id IN ($in)) ORDER BY court_award_artisan_id"),
        ];
    }

    /** Removes what the routes created (by fixture scope ids), then every seeded row. */
    public function cleanup(): void
    {
        $ids = $this->courtIds();
        if ($ids !== []) {
            $in = implode(',', $ids);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "court_award_artisan WHERE court_award_id IN (SELECT court_award_id FROM " . DB_PREFIX . "court_award WHERE court_id IN ($in))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "court_award WHERE court_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "court_note WHERE court_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "court WHERE court_id IN ($in)");
        }
        $this->fx->cleanup();
    }
}

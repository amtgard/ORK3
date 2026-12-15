<?php

declare(strict_types=1);

/**
 * Attendance rows for the battle game suggestion tests (phase 8). Used together with BattleGameFixture
 * (or BattleGameFieldFixture): needs its $pdo and its player()/park() helpers. Not the same thing as
 * AttendanceFixture (a full class for the attendance page tests): helpers here start with bga so the
 * two never clash. Rows are removed by mundane id in bgaCleanup(), which the test's tearDown calls
 * before the fixture teardown deletes the players.
 */
trait BattleGameAttendanceFixture
{
    /** @var list<int> */
    private array $bgaRows = [];

    /** @var list<int> */
    private array $bgaPlays = [];

    /**
     * Sign a player in. $o: date (Y-m-d, default today), class_id, event_id, online.
     * Returns the attendance_id.
     */
    private function bgaSignIn(int $parkId, int $kingdomId, int $mundaneId, array $o = []): int
    {
        $date = $o['date'] ?? date('Y-m-d');
        $ts   = strtotime($date);
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'attendance
             (park_id, kingdom_id, mundane_id, persona, class_id, date, credits, note, flavor, by_whom_id, entered_at,
              entry_method, event_id, event_calendardetail_id, online, date_year, date_month, date_week3, date_week6)
             VALUES (?, ?, ?, \'BGLTEST\', ?, ?, 1, \'\', \'\', ?, NOW(), \'manual\', ?, 0, ?, ?, ?, 0, 0)'
        );
        $st->execute([$parkId, $kingdomId, $mundaneId, (int) ($o['class_id'] ?? 0), $date, $mundaneId, (int) ($o['event_id'] ?? 0),
            (int) ($o['online'] ?? 0), (int) date('Y', $ts), (int) date('n', $ts)]);
        return $this->bgaRows[] = (int) $this->pdo->lastInsertId();
    }

    /** Count of attendance rows at a park (the suggestion code must never change this). */
    private function bgaRowCount(int $parkId): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE park_id = ' . (int) $parkId)->fetchColumn();
    }

    /** Insert a play row directly (a past date, a given logger). Returns the play_id. */
    private function bgaPlay(int $gameId, int $parkId, string $playedOn, int $loggedBy, array $o = []): int
    {
        $id = $this->bglInsert('battlegame_play', [
            'battlegame_id' => $gameId, 'park_id' => $parkId, 'played_on' => $playedOn, 'logged_by' => $loggedBy,
            'player_count' => $o['player_count'] ?? null, 'layout_id' => $o['layout_id'] ?? null,
            'created_at' => $o['created_at'] ?? date('Y-m-d H:i:s'),
        ]);
        return $this->bgaPlays[] = $id;
    }

    private function bgaCleanup(): void
    {
        if ($this->bgaRows) {
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'attendance WHERE attendance_id IN (' . implode(',', array_map('intval', $this->bgaRows)) . ')');
        }
        $this->bgaRows = [];
        $this->bgaPlays = [];
    }
}

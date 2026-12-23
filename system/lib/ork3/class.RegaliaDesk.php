<?php

/**
 * The Regalia Desk of a kingdom or park: its unfinished court pieces and the
 * group reminder to players whose starter sizes are missing.
 *
 * A desk never shows a viewer their own awards (only recipients they may send
 * for are listed or counted), and the reminder takes no input from awards, items
 * or jobs and can be aimed at nobody.
 */
class RegaliaDesk extends Regalia
{
    private const REMINDER_MESSAGE = 'A few sizes are missing from your regalia profile. Three are enough to get started. Everyone here with missing sizes gets this message.';

    private const TOO_FEW = 'Too few people to remind without singling someone out. Mention it at your next park day.';

    private const MIN_RECIPIENTS = 5;

    private const COOLDOWN_DAYS = 60;

    /**
     * The kingdom desk is for the kingdom's officers and active coordinators,
     * the park desk for park officers and those above them.
     */
    public static function canOpenDesk(int $uid, string $scope, int $id): bool
    {
        if ($uid <= 0 || $id <= 0) {
            return false;
        }
        if ($scope === 'park') {
            return self::officerOver($uid, ['park_id' => $id, 'kingdom_id' => 0]);
        }

        return $scope === 'kingdom' && (self::officerOver($uid, ['park_id' => 0, 'kingdom_id' => $id])
            || (self::inGoodStanding(self::mundaneRow($uid)) && self::coordinatorOver($uid, ['kingdom_id' => $id])));
    }

    /**
     * The kingdoms whose desk $uid may open as their coordinator.
     *
     * @return list<int>
     */
    public static function desksFor(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $rows = self::rows('SELECT kingdom_id FROM ' . DB_PREFIX . "regalia_coordinator WHERE mundane_id = {$uid} ORDER BY kingdom_id");

        return array_values(array_filter(
            array_map('intval', array_column($rows, 'kingdom_id')),
            static fn (int $kingdomId): bool => self::canOpenDesk($uid, 'kingdom', $kingdomId)
        ));
    }

    /**
     * Unfinished pieces on lines that are not skipped, for this kingdom's or
     * park's courts that are undated, upcoming or up to six months past, and only
     * for recipients $uid may send for. Each row is an itemsFor() item with its
     * line, court and recipient. CanPlan says the viewer can open that court.
     *
     * @return array{Status: int, Error?: string, Jobs?: list<array<string, mixed>>, Counts?: array{NeedsMaker: int, NotSent: int, WaitingSizes: int, InProgress: int}}
     */
    public static function jobs(int $uid, string $scope, int $id): array
    {
        if (!self::canOpenDesk($uid, $scope, $id)) {
            return self::refuse(3, 'You cannot open this Regalia Desk.');
        }
        $column = $scope === 'park' ? 'c.park_id' : 'c.kingdom_id';
        $lines = self::asUtf8mb4(static fn (): array => self::rows(
            'SELECT ca.court_award_id, ca.mundane_id, m.persona, IFNULL(ka.name, aw.name) AS award_name,
                    c.court_id, c.name AS court_name, c.court_date, c.kingdom_id, c.park_id
             FROM ' . DB_PREFIX . 'court c
             JOIN ' . DB_PREFIX . 'court_award ca ON ca.court_id = c.court_id
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ca.mundane_id
             LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ca.kingdomaward_id
             LEFT JOIN ' . DB_PREFIX . "award aw ON aw.award_id = ka.award_id
             WHERE {$column} = {$id} AND ca.status <> 'cancelled'
               AND (c.court_date IS NULL OR c.court_date = '0000-00-00' OR c.court_date >= CURDATE() - INTERVAL 6 MONTH)
               AND EXISTS (SELECT 1 FROM " . DB_PREFIX . 'court_regalia_item i
                           WHERE i.court_award_id = ca.court_award_id AND i.status NOT IN (' . self::FINISHED . "))
             ORDER BY (c.court_date IS NULL OR c.court_date = '0000-00-00'), NULLIF(c.court_date, '0000-00-00'), c.court_id, m.persona, ca.court_award_id"
        ));

        $may = self::assignable($uid, array_column($lines, 'mundane_id'));
        $lines = array_values(array_filter($lines, static fn (array $line): bool => isset($may[(int) $line['mundane_id']])));
        $items = RegaliaCourt::itemsFor($uid, array_column($lines, 'court_award_id'));

        $jobs = $canPlan = [];
        $counts = ['NeedsMaker' => 0, 'NotSent' => 0, 'WaitingSizes' => 0, 'InProgress' => 0];
        foreach ($lines as $line) {
            $courtId = (int) $line['court_id'];
            $canPlan[$courtId] ??= (bool) Ork3::$Lib->court->canManage($uid, (int) $line['kingdom_id'], (int) $line['park_id']);
            foreach ($items[(int) $line['court_award_id']] ?? [] as $item) {
                if (in_array($item['Status'], [Court::REGALIA_COMPLETE, Court::REGALIA_NOT_NEEDED], true)) {
                    continue;
                }
                $recipient = (int) $line['mundane_id'];
                $counts['NeedsMaker'] += $item['MakerId'] === 0 ? 1 : 0;
                $counts['NotSent'] += $item['MakerId'] > 0 && $item['MakerId'] !== $recipient
                    && !$item['Mine'] && !in_array($item['Sent'], ['open', 'self'], true) ? 1 : 0;
                $counts['WaitingSizes'] += ($item['Readiness']['State'] ?? '') === 'missing' ? 1 : 0;
                $counts['InProgress'] += $item['Status'] === Court::REGALIA_IN_PROGRESS ? 1 : 0;
                $jobs[] = $item + [
                    'CourtAwardId' => (int) $line['court_award_id'],
                    'MundaneId' => $recipient,
                    'Persona' => (string) $line['persona'],
                    'AwardName' => (string) $line['award_name'],
                    'CourtId' => $courtId,
                    'CourtName' => (string) $line['court_name'],
                    'CourtDate' => self::realDate($line['court_date']),
                    'CanPlan' => $canPlan[$courtId],
                ];
            }
        }

        return ['Status' => 0, 'Jobs' => $jobs, 'Counts' => $counts];
    }

    /**
     * How many active players here have the starter sizes. No names.
     *
     * @return array{Status: int, Error?: string, Given?: int, Active?: int}
     */
    public static function sizes(int $uid, string $scope, int $id): array
    {
        if (!self::canOpenDesk($uid, $scope, $id)) {
            return self::refuse(3, 'You cannot open this Regalia Desk.');
        }
        $players = self::activePlayers($scope, $id);

        return [
            'Status' => 0,
            'Given' => count(array_filter($players, static fn (array $p): bool => $p['complete'])),
            'Active' => count($players),
        ];
    }

    /**
     * The group reminder to every active player here whose starter set is
     * incomplete and who has not opted out. $send false previews it and writes
     * nothing. Refused for fewer than five people, and within 60 days of the last
     * one for this kingdom or park.
     *
     * @return array{Status: int, Error?: string, Recipients?: int, Message?: string, LastSentAt?: string}
     */
    public static function reminder(int $uid, string $scope, int $id, bool $send): array
    {
        if (!self::canOpenDesk($uid, $scope, $id)) {
            return self::refuse(3, 'You cannot send reminders for this kingdom or park.');
        }
        $refusal = self::tooSoon($scope, $id);
        if ($refusal !== null) {
            return $refusal;
        }
        $recipients = array_keys(array_filter(
            self::activePlayers($scope, $id),
            static fn (array $p): bool => !$p['complete'] && !$p['optedOut']
        ));
        if (count($recipients) < self::MIN_RECIPIENTS) {
            return self::refuse(1, self::TOO_FEW) + ['Recipients' => 0, 'Message' => self::TOO_FEW];
        }
        if (!$send) {
            return ['Status' => 0, 'Recipients' => count($recipients), 'Message' => self::REMINDER_MESSAGE];
        }
        $recorded = self::record($uid, $scope, $id, count($recipients));
        if ($recorded['Status'] !== 0) {
            return $recorded;
        }
        foreach ($recipients as $player) {
            self::notify($player, 'regalia_reminder', static fn (): string => self::REMINDER_MESSAGE, 'Regalia/profile/' . $player);
        }

        return ['Status' => 0, 'Recipients' => count($recipients), 'Message' => self::REMINDER_MESSAGE, 'LastSentAt' => $recorded['LastSentAt']];
    }

    /**
     * Active: playing here, not a Legend or suspended, and seen in the last six
     * months.
     *
     * @return array<int, array{complete: bool, optedOut: bool}> by player id
     */
    private static function activePlayers(string $scope, int $id): array
    {
        $column = $scope === 'park' ? 'm.park_id' : 'm.kingdom_id';
        $starter = implode(',', array_map(self::quote(...), RegaliaCatalog::STARTER));
        $players = [];
        foreach (self::rows(
            'SELECT m.mundane_id, IFNULL(p.no_reminders, 0) AS opted_out,
                    (SELECT COUNT(*) FROM ' . DB_PREFIX . "regalia_value v
                     WHERE v.mundane_id = m.mundane_id AND v.length_cm IS NOT NULL AND v.field_key IN ({$starter})) AS done
             FROM " . DB_PREFIX . 'mundane m
             LEFT JOIN ' . DB_PREFIX . "regalia_profile p ON p.mundane_id = m.mundane_id
             WHERE {$column} = {$id} AND m.active = 1 AND m.is_legend = 0 AND m.suspended = 0
               AND EXISTS (SELECT 1 FROM " . DB_PREFIX . 'attendance a
                           WHERE a.mundane_id = m.mundane_id AND a.date >= CURDATE() - INTERVAL 6 MONTH)'
        ) as $row) {
            $players[(int) $row['mundane_id']] = [
                'complete' => (int) $row['done'] >= count(RegaliaCatalog::STARTER),
                'optedOut' => (int) $row['opted_out'] !== 0,
            ];
        }

        return $players;
    }

    /** The refusal when this kingdom or park was reminded within 60 days, else null. */
    private static function tooSoon(string $scope, int $id): ?array
    {
        $where = $scope === 'park' ? "park_id = {$id}" : "kingdom_id = {$id} AND park_id = 0";
        $last = self::rows(
            'SELECT MAX(sent_at) AS last FROM ' . DB_PREFIX . "regalia_reminder
             WHERE {$where} AND sent_at > NOW() - INTERVAL " . self::COOLDOWN_DAYS . ' DAY'
        )[0]['last'] ?? null;
        if ($last === null) {
            return null;
        }
        $at = strtotime((string) $last);
        $why = 'A reminder went out on ' . date('M j, Y', $at) . '. The next can be sent after '
            . date('M j, Y', strtotime('+' . self::COOLDOWN_DAYS . ' days', $at)) . '.';

        return self::refuse(1, $why) + ['Recipients' => 0, 'Message' => $why, 'LastSentAt' => (string) $last];
    }

    /**
     * Record a reminder, holding the kingdom's or park's row so two officers
     * pressing Send together cannot both pass the 60 day check.
     *
     * @return array<string, mixed>
     */
    private static function record(int $uid, string $scope, int $id, int $recipients): array
    {
        global $DB;
        $DB->BeginTrans();
        try {
            self::rows('SELECT 1 FROM ' . DB_PREFIX . "{$scope} WHERE {$scope}_id = {$id} FOR UPDATE");
            $refusal = self::tooSoon($scope, $id);
            if ($refusal !== null) {
                $DB->RollbackTrans();
                return $refusal;
            }
            self::write(
                'INSERT INTO ' . DB_PREFIX . "regalia_reminder ({$scope}_id, sent_by, sent_at, recipients)
                 VALUES ({$id}, {$uid}, NOW(), {$recipients})"
            );
            $at = (string) self::rows('SELECT NOW() AS at')[0]['at'];
            if (!$DB->CommitTrans()) {
                throw new RuntimeException('commit failed');
            }
        } catch (Throwable $e) {
            $DB->RollbackTrans();
            error_log('Regalia: reminder not recorded for ' . $scope . ' ' . $id . ' (' . get_class($e) . ')');
            return self::refuse(1, 'The reminder was not sent. Please try again.');
        }

        return ['Status' => 0, 'LastSentAt' => $at];
    }
}

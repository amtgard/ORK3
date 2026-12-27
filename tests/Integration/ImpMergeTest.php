<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * ORK merges and Marketing: Player::MergePlayer hands every ork_imp_* row of
 * the merged-away player to the survivor, in one transaction with the
 * memories, and Park::MergeParks refuses while the source park still has
 * Marketing content. Also the per-request memory in ImpAccess.
 *
 * Kingdom K with parks Y and Z; `dup` is merged into `keep`.
 */
final class ImpMergeTest extends TestCase
{
    use ImpPlanFixture;

    private int $K = 0;
    private int $Y = 0;
    private int $Z = 0;
    private int $admin = 0;
    private int $dup = 0;
    private int $keep = 0;
    private string $token = '';

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->K = $this->kingdom('mrgK');
        $this->Y = $this->park($this->K, 'mrgY');
        $this->Z = $this->park($this->K, 'mrgZ');
        $this->impEnable($this->K);
        $this->admin = $this->player('mrgAdm', $this->Z, $this->K);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->dup = $this->player('mrgDup', $this->Y, $this->K);
        $this->keep = $this->player('mrgKeep', $this->Y, $this->K);
        $this->token = md5('mrg' . bin2hex(random_bytes(8)));
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'session (mundane_id, token, created, last_seen, expires)
            VALUES (?, ?, NOW(), NOW(), NOW() + INTERVAL 1 HOUR)')->execute([$this->admin, $this->token]);
    }

    protected function tearDown(): void
    {
        ImpAccess::remember(false);
        if (isset($this->pdo)) {
            $m = implode(',', array_map('intval', $this->fx['mundane'] ?: [-1]));
            $pk = implode(',', array_map('intval', $this->fx['park'] ?: [-1]));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE by_whom_id IN ({$m}) OR (method_call LIKE 'Player::Merge%' AND entity_id IN ({$m})) OR (method_call LIKE 'Park::Merge%' AND entity_id IN ({$pk}))");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "legend_memory WHERE author_id IN ({$m})");
            $this->planCleanup();
        }
        $this->tearDownFixture();
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $row */
    private function put(string $table, array $row): int
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . $table . ' (' . implode(', ', array_keys($row)) . ')
            VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        return (int) $this->pdo->lastInsertId();
    }

    private function photo(int $uploader, string $status = 'active'): int
    {
        return $this->put('imp_photo', [
            'owner_kingdom_id' => $this->K, 'owner_park_id' => $this->Y, 'uploader_id' => $uploader, 'title' => 'Merge',
            'description' => '', 'release_version' => 'amr-1.0', 'credit_required' => 0, 'photographer_is_uploader' => 1,
            'photographer_credit' => '', 'attested_at' => $this->now(), 'width' => 10, 'height' => 10,
            'file_key' => bin2hex(random_bytes(16)), 'status' => $status, 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);
    }

    private function member(int $k, int $p, int $uid): void
    {
        $this->put('imp_member', ['kingdom_id' => $k, 'park_id' => $p, 'mundane_id' => $uid, 'role' => 'member', 'granted_by' => $this->admin, 'granted_at' => $this->now()]);
    }

    private function report(int $photoId, int $filer): int
    {
        return $this->put('imp_takedown', ['imp_photo_id' => $photoId, 'kind' => 'request', 'reason' => 'no_consent', 'details' => '',
            'filed_by' => $filer, 'filed_at' => $this->now(), 'status' => 'open']);
    }

    private function tally(string $table, string $where): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM ' . DB_PREFIX . $table . ' WHERE ' . $where);
    }

    private function merge(): array
    {
        return (new Player())->MergePlayer(['Token' => $this->token, 'FromMundaneId' => $this->dup, 'ToMundaneId' => $this->keep]);
    }

    // -----------------------------------------------------------------------
    // Player merge
    // -----------------------------------------------------------------------

    public function testTheSurvivorTakesOverEveryMarketingRow(): void
    {
        $this->member($this->K, 0, $this->dup);
        $photo = $this->photo($this->dup);
        $item = $this->planItem($this->K, $this->Y, $this->dup, ['title' => 'Merge', 'assignee_id' => $this->dup]);
        $this->put('imp_plan_feed', ['mundane_id' => $this->dup, 'kind' => 'mine', 'kingdom_id' => 0, 'park_id' => 0,
            'token' => bin2hex(random_bytes(20)), 'created_at' => $this->now()]);
        $series = $this->put('imp_plan_series', ['kingdom_id' => $this->K, 'park_id' => $this->Y, 'rule' => 'weekly', 'start_date' => '2026-01-01',
            'until_date' => '2026-02-01', 'template' => '{"Title":"Practice — é","AssigneeId":' . $this->dup . ',"CampaignId":0}',
            'created_by' => $this->dup, 'created_at' => $this->now()]);
        // Another player's id that merely starts with the same digits stays.
        $other = $this->put('imp_plan_series', ['kingdom_id' => $this->K, 'park_id' => $this->Y, 'rule' => 'weekly', 'start_date' => '2026-01-01',
            'until_date' => '2026-02-01', 'template' => '{"AssigneeId":' . $this->dup . '7}', 'created_by' => $this->keep, 'created_at' => $this->now()]);

        $r = $this->merge();
        $this->assertSame(0, (int) $r['Status'], json_encode($r));

        $access = new ImpAccess();
        $this->assertSame('member', $access->roleFor($this->keep, $this->K, 0), 'the team membership follows');
        $this->assertSame((string) $this->keep, (string) $this->scalar('SELECT uploader_id FROM ' . DB_PREFIX . "imp_photo WHERE imp_photo_id = {$photo}"));
        $this->assertSame(1, $this->tally('imp_plan_item', "imp_plan_item_id = {$item} AND assignee_id = {$this->keep} AND created_by = {$this->keep}"));
        $this->assertSame(1, $this->tally('imp_plan_feed', "mundane_id = {$this->keep}"));
        $tpl = fn (int $id): array => json_decode((string) $this->scalar('SELECT template FROM ' . DB_PREFIX . "imp_plan_series WHERE imp_plan_series_id = {$id}"), true);
        $this->assertSame(['Title' => 'Practice — é', 'AssigneeId' => $this->keep, 'CampaignId' => 0], $tpl($series));
        $this->assertSame((int) ($this->dup . '7'), $tpl($other)['AssigneeId']);
        $this->assertNoTraceOf($this->dup);
    }

    /** No player column of any Marketing table still names $uid. */
    private function assertNoTraceOf(int $uid): void
    {
        $cols = $this->pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . DB_PREFIX . "imp\\_%' AND DATA_TYPE = 'int'
               AND (COLUMN_NAME LIKE '%\\_by' OR COLUMN_NAME IN ('mundane_id', 'uploader_id', 'owner_id', 'assignee_id', 'actor_id'))")->fetchAll(PDO::FETCH_NUM);
        $this->assertGreaterThan(40, count($cols));
        foreach ($cols as [$t, $c]) {
            $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$t} WHERE {$c} = {$uid}"), "{$t}.{$c}");
        }
    }

    public function testWhereBothHaveARowTheSurvivorsOwnStays(): void
    {
        $this->member($this->K, $this->Y, $this->dup);
        $this->member($this->K, $this->Y, $this->keep);
        $item = $this->planItem($this->K, $this->Y, $this->keep, ['title' => 'Merge']);
        foreach ([$this->dup => 'd', $this->keep => 'k'] as $uid => $t) {
            $this->put('imp_plan_feed', ['mundane_id' => $uid, 'kind' => 'mine', 'kingdom_id' => 0, 'park_id' => 0, 'token' => str_repeat($t, 40), 'created_at' => $this->now()]);
            $this->put('imp_user_mark', ['mundane_id' => $uid, 'mark' => 'reports_seen', 'marked_at' => $this->now()]);
            $this->put('imp_scope_mark', ['kingdom_id' => $this->K, 'park_id' => $this->Y, 'mundane_id' => $uid, 'mark' => 'team_reviewed', 'marked_at' => $this->now()]);
            $this->put('imp_plan_notice', ['imp_plan_item_id' => $item, 'kind' => 'due', 'ref' => 0, 'mundane_id' => $uid, 'sent_at' => $this->now()]);
        }

        $r = $this->merge();
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        foreach (['imp_member', 'imp_plan_feed', 'imp_user_mark', 'imp_scope_mark', 'imp_plan_notice'] as $t) {
            $this->assertSame(1, $this->tally($t, "mundane_id = {$this->keep}"), $t);
        }
        $this->assertSame(str_repeat('k', 40), (string) $this->scalar('SELECT token FROM ' . DB_PREFIX . "imp_plan_feed WHERE mundane_id = {$this->keep}"), "the survivor's calendar link keeps working");
        $this->assertNoTraceOf($this->dup);
    }

    public function testAReportOnTheMergedPlayersPhotoStaysOpenForSomeoneElse(): void
    {
        $this->officer($this->keep, AUTH_PARK, $this->Y, AUTH_CREATE);
        $byDup = $this->photo($this->dup, 'hidden');
        $byKeep = $this->photo($this->keep, 'hidden');
        $reports = [$this->report($byDup, $this->keep), $this->report($byKeep, $this->dup)];
        $this->assertSame(0, (int) $this->merge()['Status']);

        $td = new ImpTakedown();
        foreach ($reports as $id) {
            $this->assertSame(1, $this->tally('imp_takedown', "imp_takedown_id = {$id} AND status = 'open' AND filed_by = {$this->keep}"));
            $td->setActor($this->keep);
            $r = $td->decide($id, 'reinstate', 'It is fine');
            $this->assertSame(3, $r['Status'], 'uploader and reporter in one can not bring it back');
            $td->setActor($this->admin);
            $this->assertSame(0, $td->decide($id, 'reinstate', 'Checked')['Status']);
        }
    }

    public function testAMarketingFailureStopsTheMergeWithNothingChanged(): void
    {
        $this->member($this->K, 0, $this->dup);
        $legend = $this->put('legend_memory', ['mundane_id' => $this->keep, 'author_id' => $this->dup, 'body' => 'x'] + $this->memoryDefaults());
        $real = Ork3::$Lib->impaccess;
        foreach ([false, true] as $throws) {
            Ork3::$Lib->impaccess = new class ($throws) extends ImpAccess {
                public function __construct(private bool $throws)
                {
                    parent::__construct();
                }

                public function mergePlayer(int $from, int $to): bool
                {
                    if ($this->throws) {
                        throw new RuntimeException('forced by ImpMergeTest');
                    }
                    return parent::mergePlayer($from, $to) && false;
                }
            };
            try {
                $r = $this->merge();
            } finally {
                Ork3::$Lib->impaccess = $real;
            }
            $this->assertNotSame(0, (int) $r['Status']);
            $this->assertStringContainsString('stopped before the player was removed', (string) $r['Detail']);
            $this->assertSame(1, $this->tally('mundane', "mundane_id = {$this->dup}"), 'the player is still there');
            $this->assertSame(1, $this->tally('imp_member', "mundane_id = {$this->dup}"), 'and so is the membership');
            $this->assertSame(1, $this->tally('legend_memory', "author_id = {$this->dup}"), 'memories rolled back too');
        }
        $this->assertGreaterThan(0, $legend);
    }

    /** NOT NULL columns of legend_memory without a default, filled neutrally. */
    private function memoryDefaults(): array
    {
        $out = [];
        foreach ($this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'legend_memory')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if ($c['Null'] === 'NO' && $c['Default'] === null && $c['Extra'] === '' && !in_array($c['Field'], ['mundane_id', 'author_id', 'body'], true)) {
                $out[$c['Field']] = str_contains($c['Type'], 'date') ? $this->now() : (str_contains($c['Type'], 'int') ? 0 : '');
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Park merge
    // -----------------------------------------------------------------------

    public function testAParkWithMarketingContentIsNotMergedAway(): void
    {
        $this->photo($this->keep, 'removed');
        $photo = $this->photo($this->keep);
        $this->planItem($this->K, $this->Y, $this->keep, ['title' => 'One']);
        $this->planItem($this->K, $this->Y, $this->keep, ['title' => 'Two']);
        $ask = ['Token' => $this->token, 'FromParkId' => $this->Y, 'ToParkId' => $this->Z];

        $r = (new Park())->MergeParks($ask);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame("These parks can't be merged yet", (string) $r['Error']);
        $this->assertStringContainsString('(1 photo, 2 planner items)', (string) $r['Detail']);
        $this->assertSame(2, $this->tally('mundane', "park_id = {$this->Y}"), 'no player moved');

        // Cleared (a taken-down photo's row stays): the merge goes through.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "imp_photo SET status = 'removed' WHERE imp_photo_id = {$photo}");
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "imp_plan_item WHERE park_id = {$this->Y}");
        $r = (new Park())->MergeParks($ask);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $this->assertSame(0, $this->tally('mundane', "park_id = {$this->Y}"));
    }

    public function testAnOrkAdminClearsWhatAClosedParkLeftBehind(): void
    {
        $this->planItem($this->K, $this->Y, $this->keep, ['title' => 'Left', 'is_private' => 1]);
        foreach (['print', 'image'] as $module) {
            $this->put('imp_design', ['module' => $module, 'kingdom_id' => $this->K, 'park_id' => $this->Y, 'name' => 'Left', 'doc' => '{}',
                'status' => 'active', 'rev' => 1, 'created_by' => $this->keep, 'created_at' => $this->now(), 'updated_by' => $this->keep, 'updated_at' => $this->now()]);
        }
        $this->put('imp_press_item', ['kingdom_id' => $this->K, 'park_id' => $this->Y, 'type' => 'release', 'title' => 'Left', 'summary' => '', 'body' => '{}',
            'draft_body' => '', 'status' => 'draft', 'audience' => 'public', 'created_by' => $this->keep, 'created_at' => $this->now(),
            'updated_by' => $this->keep, 'updated_at' => $this->now()]);
        $keepOther = $this->planItem($this->K, $this->Z, $this->keep, ['title' => 'Another park']);
        $photo = $this->photo($this->keep);
        $a = new ImpAccess();
        $a->setActor($this->admin);
        $this->assertSame('2 saved designs, 1 planner item, 1 press kit item', $a->parkLeftovers($this->Y));
        $this->assertSame(1, $a->clearParkLeftovers($this->Y)['Status'], 'its own tools are open while Marketing is on');

        $this->assertSame(0, $a->setEnabled($this->K, false)['Status']);
        $a->setActor($this->keep);
        $this->assertSame(3, $a->clearParkLeftovers($this->Y)['Status']);
        $a->setActor($this->admin);
        $r = $a->clearParkLeftovers($this->Y);
        $this->assertSame([0, ''], [$r['Status'], $r['Left'] ?? $r['Error']]);
        $this->assertSame('1 photo', $a->parkContent($this->Y), 'photos are never cleared in bulk');
        $this->assertSame(1, $this->tally('imp_photo', "imp_photo_id = {$photo} AND status = 'active'"));
        $this->assertSame(1, $this->tally('imp_plan_item', "imp_plan_item_id = {$keepOther}"));
    }

    // -----------------------------------------------------------------------
    // Per-request memory
    // -----------------------------------------------------------------------

    public function testRememberedAnswersAreDroppedByEveryChange(): void
    {
        ImpAccess::remember(true);
        $a = new ImpAccess();
        $a->setActor($this->admin);
        $this->assertNull($a->roleFor($this->keep, $this->K, $this->Y));
        // Changed behind its back: still the remembered answer, for this request only.
        $this->member($this->K, $this->Y, $this->keep);
        $this->assertNull($a->roleFor($this->keep, $this->K, $this->Y));
        ImpAccess::forget();
        $this->assertSame('member', $a->roleFor($this->keep, $this->K, $this->Y));

        $this->assertSame(0, $a->revoke($this->K, $this->Y, $this->keep)['Status']);
        $this->assertNull($a->roleFor($this->keep, $this->K, $this->Y));
        $this->assertSame(0, $a->grant($this->K, $this->Y, $this->keep)['Status']);
        $this->assertSame('member', (new ImpAccess())->roleFor($this->keep, $this->K, $this->Y), 'shared by every instance');

        $this->assertTrue($a->isEnabled($this->K, 0));
        $this->assertSame(0, $a->setEnabled($this->K, false)['Status']);
        $this->assertFalse($a->isEnabled($this->K, $this->Y));
        $this->assertSame(0, $a->setEnabled($this->K, true)['Status']);
        $this->assertTrue($a->isEnabled($this->K, $this->Y));

        $this->assertNull($a->roleFor($this->dup, $this->K, 0));
        $this->member($this->K, 0, $this->dup);
        $this->assertSame(0, (int) $this->merge()['Status']);
        $this->assertSame('member', $a->roleFor($this->keep, $this->K, 0), 'a player merge');
    }

    public function testAnOptOutOfPhotoTagsCoversTheTagsThatArriveWithAMerge(): void
    {
        // The kept account opted out; the account merged into it had a live tag.
        $photo = $this->photo($this->admin);
        $this->put('imp_user_mark', ['mundane_id' => $this->keep, 'mark' => ImpPhotoPlayer::OPT_OUT, 'marked_at' => $this->now()]);
        $this->put('imp_photo_player', ['imp_photo_id' => $photo, 'mundane_id' => $this->dup, 'status' => 'tagged', 'tagged_by' => $this->admin, 'tagged_at' => $this->now()]);
        $this->assertSame(0, (int) $this->merge()['Status']);
        $this->assertSame('untagged', $this->scalar('SELECT status FROM ' . DB_PREFIX . "imp_photo_player WHERE imp_photo_id = {$photo} AND mundane_id = {$this->keep}"));
    }
}

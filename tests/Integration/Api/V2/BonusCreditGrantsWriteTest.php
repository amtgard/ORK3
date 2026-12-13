<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W22WriteFixture.php';

/**
 * W-22.3 (Bonus credits write III): grant, change and revoke a player's bonus credit, through the real kernel and the
 * compiled routes (run `php tools/api-spec/build.php` first). Credits count toward class levels (award and voting
 * eligibility), so every refusal asserts that no credit row of the fixture's players changed.
 */
final class BonusCreditGrantsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['credits:write']];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['credits:write', 'admin:write']];

    private W22WriteFixture $w;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W22WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function idem(): array
    {
        return ['Idempotency-Key' => 'w22-' . $this->w->tag . '-' . (++$this->n)];
    }

    private function grant(int $player, array $body, ?int $actor, ?array $key = null, ?array $headers = null): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/players/$player/bonus-credits", ['key' => $key ?? self::KEY, 'body' => $body, 'headers' => $headers ?? $this->idem()] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function patch(int $credit, array $body, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PATCH', "/v2/bonus-credits/$credit", ['key' => self::KEY, 'body' => $body, 'actor' => $actor]);
    }

    private function revoke(int $credit, int $actor, array $query = []): \Ork\Api\Kernel\Response
    {
        return $this->call('DELETE', "/v2/bonus-credits/$credit", ['key' => self::KEY, 'actor' => $actor, 'query' => $query]);
    }

    private function body(int $category, array $extra = []): array
    {
        return $extra + ['bonus_credit_category_id' => $category, 'class_id' => $this->w->classId];
    }

    private function credit(int $id): array
    {
        return (array) $this->w->row('bonus_credit', 'bonus_credit_id', $id);
    }

    /** Every credit row of the fixture's players, as a comparable snapshot. */
    private function snapshot(): array
    {
        $in = implode(',', array_map('intval', $this->w->players()));
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . "bonus_credit WHERE mundane_id IN ($in) ORDER BY bonus_credit_id");
    }

    private function fields(\Ork\Api\Kernel\Response $r): array
    {
        return array_column($this->json($r)['errors'] ?? [], 'field');
    }

    // ---- boundary --------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catRepeat);
        $this->assertBoundary('createPlayerBonusCredit', ['player_id' => $w->target], $this->body($w->catRepeat), null, $this->idem());
        $this->assertBoundary('updateBonusCredit', ['bonus_credit_id' => $c], ['credits' => 0.5]);
        $this->assertBoundary('deleteBonusCredit', ['bonus_credit_id' => $c]);
        $this->assertCount(1, $this->snapshot());
        $this->assertNull($this->credit($c)['revoked_at']);
    }

    // ---- grant -----------------------------------------------------------------------------------------------------

    public function testAParkOfficerGrantsAtTheirPark(): void
    {
        $w = $this->w;
        $date = $this->dbDate(-3);
        $r = $this->grant($w->target, $this->body($w->catOnce, ['credits' => 1.5, 'date' => $date, 'note' => 'Taught.', 'scope_type' => 'park', 'scope_id' => $w->park]), $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCreditChange');
        $this->assertSame("/api/v2/players/{$w->target}/bonus-credits", $this->header($r, 'Location'));
        $data = $this->json($r)['data'];
        $this->assertTrue($data['changed']);
        $this->assertSame(0.5, (float) $data['remaining']);
        $this->assertSame($w->target, (int) $data['credit']['player_id']);
        $this->assertSame($date, $data['credit']['date']);
        $this->assertSame($w->parkOfficer, (int) $data['credit']['granted_by']);
        $row = $this->credit((int) $data['bonus_credit_id']);
        $this->assertSame('1.50', (string) $row['credits']);
        $this->assertSame((string) $w->parkOfficer, (string) $row['granted_by']);
        $this->assertSame('Taught.', $row['note']);
        $this->assertCount(1, $w->dangerAudit('grant', 'Player', $w->target));
        // No page named: the player's home park stands in, and what is left (0.5) is the default amount.
        $r = $this->grant($w->target, $this->body($w->catOnce), $w->parkOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame(0.5, (float) $this->json($r)['data']['credit']['credits']);
        $this->assertSame(0.0, (float) $this->json($r)['data']['remaining']);
        $this->assertSame(2.0, $w->live($w->target, $w->catOnce));
    }

    public function testAOnceOnlyAllowanceIsNeverExceeded(): void
    {
        $w = $this->w;
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catOnce, ['credits' => 1.5]), $w->definer)->status);
        $r = $this->grant($w->target, $this->body($w->catOnce, ['credits' => 1]), $w->definer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.credits'], $this->fields($r));
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catOnce), $w->definer)->status);
        $this->assertProblem($this->grant($w->target, $this->body($w->catOnce, ['credits' => 0.25]), $w->definer), 409, 'conflict');
        $this->assertSame(2.0, $w->live($w->target, $w->catOnce));
        // A repeatable one caps each grant, not the total.
        $this->assertProblem($this->grant($w->target, $this->body($w->catRepeat, ['credits' => 2]), $w->definer), 422, 'validation_failed');
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catRepeat), $w->definer)->status);
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catRepeat), $w->definer)->status);
        $this->assertSame(2.0, $w->live($w->target, $w->catRepeat));
    }

    public function testConcurrentGrantsAreSerialised(): void
    {
        $w = $this->w;
        // Another request holds this player's lock for the category: the wrapper does not run the grant beside it.
        $name = ApiDataBonusCredits::credit_lock_name($w->catOnce, $w->target);
        $this->assertSame(1, (int) $this->pdo->query('SELECT GET_LOCK(' . $this->pdo->quote($name) . ', 0)')->fetchColumn());
        try {
            $data = new class () extends ApiDataBonusCredits {
                protected function lock_wait(): int
                {
                    return 0;
                }
            };
            $r = $data->grant_credit($w->definer, $w->target, $w->catOnce, $w->classId, 2.0, null, '', '', 0);
            $this->assertTrue($r['Busy'] ?? false);
            $this->assertSame([], $this->snapshot());
            $u = $data->update_credit($w->definer, $w->credit($w->target, $w->catOnce), null, 2.0);
            $this->assertTrue($u['Busy'] ?? false);
            $this->assertSame(1.0, $w->live($w->target, $w->catOnce));
        } finally {
            $this->pdo->query('SELECT RELEASE_LOCK(' . $this->pdo->quote($name) . ')')->fetchColumn();
        }
        // Released: the grant runs and the allowance holds (1 held, 1 left).
        $data = new ApiDataBonusCredits();
        $this->assertSame(0, $data->grant_credit($w->definer, $w->target, $w->catOnce, $w->classId, null, null, '', '', 0)['Status']);
        $this->assertSame(2.0, $w->live($w->target, $w->catOnce));
        $this->assertSame(3, $data->grant_credit($w->definer, $w->target, $w->catOnce, $w->classId, null, null, '', '', 0)['Status']);
        $this->assertSame(2.0, $w->live($w->target, $w->catOnce));
    }

    public function testTheKingdomFamilyAndOutsideCredits(): void
    {
        $w = $this->w;
        // RT-21: from a park page, to any player of the credit's kingdom family (a principality's player, another park's).
        $this->assertSame(201, $this->grant($w->prinPlayer, $this->body($w->catRepeat, ['scope_type' => 'park', 'scope_id' => $w->park]), $w->parkOfficer)->status);
        $this->assertSame(201, $this->grant($w->target2, $this->body($w->catRepeat, ['scope_type' => 'park', 'scope_id' => $w->park]), $w->parkOfficer)->status);
        // Without a page, the player's own park decides, and this officer holds nothing there.
        $this->assertProblem($this->grant($w->target2, $this->body($w->catRepeat), $w->parkOfficer), 403, 'forbidden');
        // Another kingdom's player: only while that kingdom accepts outside credits (the default).
        $this->assertSame(201, $this->grant($w->farPlayer, $this->body($w->catRepeat, ['scope_type' => 'kingdom', 'scope_id' => $w->k]), $w->definer)->status);
        $this->call('PUT', "/v2/kingdoms/{$w->far}/bonus-credit-outside-setting", ['key' => self::KEY, 'actor' => $w->farDefiner, 'body' => ['accepts_outside' => false]]);
        $before = $this->snapshot();
        $this->assertProblem($this->grant($w->farPlayer, $this->body($w->catRepeat, ['scope_type' => 'kingdom', 'scope_id' => $w->k]), $w->definer), 403, 'forbidden');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1.0, $w->live($w->farPlayer, $w->catRepeat));
    }

    public function testCrossTenantGrantsAreRefusedAndWriteNothing(): void
    {
        $w = $this->w;
        $cases = [
            'far officer, own page, our credit' => [$w->farOfficer, $w->target, $this->body($w->catOnce, ['scope_type' => 'park', 'scope_id' => $w->farPark])],
            'far officer, our page' => [$w->farOfficer, $w->target, $this->body($w->catOnce, ['scope_type' => 'park', 'scope_id' => $w->park])],
            'far definer, our kingdom page' => [$w->farDefiner, $w->target, $this->body($w->catOnce, ['scope_type' => 'kingdom', 'scope_id' => $w->k])],
            'far definer, home park' => [$w->farDefiner, $w->target, $this->body($w->catOnce)],
            'park officer, kingdom page' => [$w->parkOfficer, $w->target, $this->body($w->catOnce, ['scope_type' => 'kingdom', 'scope_id' => $w->k])],
            'definer, far credit, own page' => [$w->definer, $w->target, $this->body($w->catFar, ['scope_type' => 'kingdom', 'scope_id' => $w->k])],
            'unadopted Amtgard-wide credit' => [$w->definer, $w->target, $this->body($w->catOrk, ['scope_type' => 'kingdom', 'scope_id' => $w->k])],
            'stranger' => [$w->stranger, $w->target, $this->body($w->catOnce)],
            'player to themself' => [$w->target, $w->target, $this->body($w->catOnce)],
            'admin without admin:write' => [$w->admin, $w->target, $this->body($w->catOnce)],
        ];
        foreach ($cases as $label => [$actor, $player, $body]) {
            $this->assertProblem($this->grant($player, $body, $actor), 403, 'forbidden');
            $this->assertSame([], $this->snapshot(), $label);
        }
        $r = $this->grant($w->target, $this->body($w->catOnce), $w->admin, self::ADMIN_KEY);
        $this->assertSame(201, $r->status, (string) $r->body);
    }

    public function testAGranterGrantsWithinTheirRows(): void
    {
        $w = $this->w;
        $one = $w->person($w->k, $w->park, 'OneGranter');
        $w->fx->insert('bonus_credit_granter', ['kingdom_id' => $w->k, 'mundane_id' => $one, 'category_id' => $w->catRepeat, 'added_by' => $w->definer, 'added_at' => '2026-11-01 00:00:00']);
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catOnce), $w->granter)->status);
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catRepeat), $one)->status);
        $this->assertProblem($this->grant($w->target2, $this->body($w->catOnce), $one), 403, 'forbidden');
        $this->assertSame(0.0, $w->live($w->target2, $w->catOnce));
    }

    public function testGrantInputRefusals(): void
    {
        $w = $this->w;
        $cases = [
            'unknown category' => [$this->body(2147000000), 422, 'body.bonus_credit_category_id'],
            'inactive class' => [['class_id' => $w->inactiveClass] + $this->body($w->catOnce), 422, 'body.class_id'],
            'not a quarter' => [$this->body($w->catOnce, ['credits' => 0.3]), 422, 'body.credits'],
            'too many' => [$this->body($w->catOnce, ['credits' => 11]), 422, 'body.credits'],
            'a future date' => [$this->body($w->catOnce, ['date' => $this->dbDate(2)]), 422, 'body.date'],
            'before 1983' => [$this->body($w->catOnce, ['date' => '1982-12-31']), 422, 'body.date'],
            'not a date' => [$this->body($w->catOnce, ['date' => '2026-02-30']), 422, 'body.date'],
            'half a page' => [$this->body($w->catOnce, ['scope_type' => 'park']), 422, 'body.scope_id'],
            'a giver' => [$this->body($w->catOnce, ['granted_by' => $w->farDefiner]), 422, 'body.granted_by'],
            'a player in the body' => [$this->body($w->catOnce, ['player_id' => $w->target2]), 422, 'body.player_id'],
            'a source' => [$this->body($w->catOnce, ['source_type' => 'survey']), 422, 'body.source_type'],
            'a long note' => [$this->body($w->catOnce, ['note' => str_repeat('n', 201)]), 422, 'body.note'],
        ];
        foreach ($cases as $label => [$body, $status, $field]) {
            $r = $this->grant($w->target, $body, $w->definer);
            $this->assertProblem($r, $status, 'validation_failed');
            $this->assertContains($field, $this->fields($r), $label . ': ' . $r->body);
        }
        $this->assertProblem($this->grant($w->target, $this->body($w->catArchived), $w->definer), 409, 'conflict');
        $this->assertProblem($this->grant(2147000000, $this->body($w->catOnce), $w->definer), 404, 'not_found');
        $legend = $w->person($w->k, $w->park, 'Legend');
        $w->fx->updatePlayer($legend, ['is_legend' => 1]);
        $this->assertProblem($this->grant($legend, $this->body($w->catOnce), $w->definer), 403, 'forbidden');
        $this->assertSame([], $this->snapshot());
        $this->assertSame(0, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'bonus_credit WHERE mundane_id = ?', [$legend]));
    }

    public function testIdempotencyIsRequiredAndAReplayGrantsOnce(): void
    {
        $w = $this->w;
        $r = $this->grant($w->target, $this->body($w->catRepeat), $w->definer, null, []);
        $this->assertProblem($r, 400, 'idempotency_key_required');
        $h = $this->idem();
        $first = $this->grant($w->target, $this->body($w->catRepeat), $w->definer, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $second = $this->grant($w->target, $this->body($w->catRepeat), $w->definer, null, $h);
        $this->assertSame(201, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data']['bonus_credit_id'], $this->json($second)['data']['bonus_credit_id']);
        $this->assertCount(1, $this->snapshot());
        $this->assertProblem($this->grant($w->target, $this->body($w->catRepeat, ['credits' => 0.5]), $w->definer, null, $h), 422, 'idempotency_key_reuse');
        $this->assertCount(1, $this->snapshot());
    }

    // ---- change ----------------------------------------------------------------------------------------------------

    public function testChangingAClassOrAmount(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catOnce, ['credits' => 0.5]);
        $w->credit($w->target, $w->catOnce, ['credits' => 1.0]);
        $r = $this->patch($c, ['class_id' => $w->classId2, 'credits' => 1.0], $w->parkOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCreditChange');
        $this->assertTrue($this->json($r)['data']['changed']);
        $this->assertSame(0.0, (float) $this->json($r)['data']['remaining']);
        $this->assertSame((string) $w->classId2, (string) $this->credit($c)['class_id']);
        $this->assertSame('1.00', (string) $this->credit($c)['credits']);
        $this->assertCount(1, $w->dangerAudit('update', 'Player', $w->target));
        // Nothing new: changed false, no audit.
        $same = $this->patch($c, ['credits' => 1], $w->parkOfficer);
        $this->assertSame(200, $same->status);
        $this->assertFalse($this->json($same)['data']['changed']);
        $this->assertSame(200, $this->patch($c, [], $w->parkOfficer)->status);
        $this->assertCount(1, $w->dangerAudit('update', 'Player', $w->target));
    }

    public function testAChangeNeverInflatesPastTheAllowance(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catOnce, ['credits' => 0.5]);
        $w->credit($w->target, $w->catOnce, ['credits' => 1.5]);
        $r = $this->patch($c, ['credits' => 1], $w->definer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.credits'], $this->fields($r));
        $rep = $w->credit($w->target, $w->catRepeat);
        $this->assertProblem($this->patch($rep, ['credits' => 2], $w->definer), 422, 'validation_failed');
        $this->assertProblem($this->patch($rep, ['credits' => 11], $w->definer), 422, 'validation_failed');
        $this->assertSame(2.0, $w->live($w->target, $w->catOnce));
        $this->assertSame(1.0, $w->live($w->target, $w->catRepeat));
    }

    public function testNoGenericPatchReachesAnotherField(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catRepeat);
        $before = $this->credit($c);
        foreach (['date' => '2026-01-01', 'note' => 'x', 'bonus_credit_category_id' => $w->catOnce, 'player_id' => $w->target2, 'granted_by' => $w->definer, 'revoked_at' => null, 'revoked' => false] as $prop => $value) {
            $r = $this->patch($c, [$prop => $value], $w->definer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.' . $prop, $this->fields($r), $prop);
        }
        $this->assertSame($before, $this->credit($c));
        // A revoked credit is not changed back to life or re-valued.
        $gone = $w->credit($w->target, $w->catRepeat, ['revoked_at' => '2026-11-03 00:00:00', 'revoked_by' => $w->definer]);
        $this->assertProblem($this->patch($gone, ['credits' => 1], $w->definer), 409, 'conflict');
        $this->assertSame('2026-11-03 00:00:00', $this->credit($gone)['revoked_at']);
    }

    public function testCrossTenantChangesAreRefused(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catRepeat, ['credits' => 0.5]);
        $park2Officer = $w->person($w->k, $w->park2, 'Park2Officer');
        $w->grant($park2Officer, ['park_id' => $w->park2], 'edit');
        foreach (['far definer' => $w->farDefiner, 'far officer' => $w->farOfficer, 'another park\'s officer' => $park2Officer, 'stranger' => $w->stranger, 'the player' => $w->target, 'admin without admin:write' => $w->admin] as $who => $actor) {
            $this->assertProblem($this->patch($c, ['credits' => 1], $actor), 403, 'forbidden');
            $this->assertProblem($this->revoke($c, $actor), 403, 'forbidden');
            $this->assertSame('0.50', (string) $this->credit($c)['credits'], $who);
            $this->assertNull($this->credit($c)['revoked_at'], $who);
        }
        $this->assertProblem($this->patch(2147000000, ['credits' => 1], $w->definer), 404, 'not_found');
        $this->assertProblem($this->revoke(2147000000, $w->definer), 404, 'not_found');
        // A kingdom granter's row covers it.
        $this->assertSame(200, $this->patch($c, ['credits' => 1], $w->granter)->status);
    }

    // ---- revoke ----------------------------------------------------------------------------------------------------

    public function testRevokingACredit(): void
    {
        $w = $this->w;
        $c = $w->credit($w->target, $w->catOnce, ['credits' => 2.0]);
        $r = $this->revoke($c, $w->parkOfficer, ['note' => 'Entered twice.']);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->credit($c);
        $this->assertNotNull($row['revoked_at']);
        $this->assertSame((string) $w->parkOfficer, (string) $row['revoked_by']);
        $this->assertSame('Entered twice.', $row['revoke_note']);
        $this->assertSame(0.0, $w->live($w->target, $w->catOnce));
        // Again: nothing changes.
        $this->assertSame(204, $this->revoke($c, $w->definer, ['note' => 'other'])->status);
        $this->assertSame($row, $this->credit($c));
        $this->assertCount(1, $w->dangerAudit('revoke', 'Player', $w->target));
        // The allowance is free again.
        $this->assertSame(201, $this->grant($w->target, $this->body($w->catOnce), $w->definer)->status);
        $this->assertProblem($this->revoke($c, $w->definer, ['note' => str_repeat('n', 201)]), 422, 'validation_failed');
    }

    public function testTheGiverKeepsTheirCreditAfterTheirOffice(): void
    {
        $w = $this->w;
        // RT-25: a kingdom EDIT officer grants, loses the office, and may still change and revoke what they gave (only that).
        $officer = $w->person($w->k, $w->park, 'Former');
        $grant = $w->grant($officer, ['kingdom_id' => $w->k], 'edit');
        $r = $this->grant($w->target2, $this->body($w->catRepeat, ['credits' => 0.5]), $officer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $mine = (int) $this->json($r)['data']['bonus_credit_id'];
        $theirs = $w->credit($w->target2, $w->catRepeat);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'authorization WHERE authorization_id = ?')->execute([$grant]);
        $this->assertProblem($this->grant($w->target2, $this->body($w->catRepeat), $officer), 403, 'forbidden');
        $this->assertProblem($this->patch($theirs, ['credits' => 0.5], $officer), 403, 'forbidden');
        $this->assertProblem($this->revoke($theirs, $officer), 403, 'forbidden');
        $this->assertSame(200, $this->patch($mine, ['credits' => 1], $officer)->status);
        $this->assertSame(204, $this->revoke($mine, $officer)->status);
        $this->assertNull($this->credit($theirs)['revoked_at']);
    }

    public function testALegendsCreditIsKept(): void
    {
        $w = $this->w;
        $legend = $w->person($w->k, $w->park, 'Legend');
        $c = $w->credit($legend, $w->catRepeat, ['credits' => 0.5]);
        $w->fx->updatePlayer($legend, ['is_legend' => 1]);
        $this->assertProblem($this->patch($c, ['credits' => 1], $w->parkOfficer), 403, 'forbidden');
        $this->assertProblem($this->revoke($c, $w->parkOfficer), 403, 'forbidden');
        $this->assertSame('0.50', (string) $this->credit($c)['credits']);
        $this->assertNull($this->credit($c)['revoked_at']);
    }

    // ---- acting key ------------------------------------------------------------------------------------------------

    public function testAnActingKeyGrantsAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['credits:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->parkOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        unset($_SESSION['is_authorized_mundane_id']); // see BonusCreditCategoriesWriteTest::testAnActingKeyCreatesAsItsOwner
        $r = $this->grant($w->target, $this->body($w->catRepeat), null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = (int) $this->json($r)['data']['bonus_credit_id'];
        $this->assertSame((string) $w->parkOfficer, (string) $this->credit($id)['granted_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->parkOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createPlayerBonusCredit', $audit[0]['operation']);
        $this->assertSame((string) $w->parkOfficer, (string) $w->dangerAudit('grant', 'Player', $w->target)[0]['by_whom_id']);
        // A far owner's key is refused and grants nothing.
        $far = ['owner_mundane_id' => $w->farOfficer] + $key;
        $this->assertProblem($this->grant($w->target, $this->body($w->catRepeat), null, $far), 403, 'forbidden');
        $this->assertCount(1, $this->snapshot());
    }
}

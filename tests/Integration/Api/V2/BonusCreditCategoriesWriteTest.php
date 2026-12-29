<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W22WriteFixture.php';

/**
 * W-22.1 (Bonus credits write I): category create, archive and restore, through the real kernel and the compiled routes
 * (run `php tools/api-spec/build.php` first). Policy `domain`: BonusCredit decides (CREATE on the defining kingdom, an ORK
 * admin for an Amtgard-wide category); the wrapper normalises its 1/3 vocabulary. Every refusal asserts that no
 * fixture row changed; counts are scoped to the fixture's kingdoms and names.
 */
final class BonusCreditCategoriesWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['credits:write']];

    private W22WriteFixture $w;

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

    private function req(string $method, string $path, ?array $body, ?int $actor, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        $opts = ['key' => $key ?? self::KEY] + ($actor !== null ? ['actor' => $actor] : []) + ($headers !== [] ? ['headers' => $headers] : []);
        if ($body !== null) {
            $opts['body'] = $body;
        }
        return $this->call($method, $path, $opts);
    }

    private function create(array $body, ?int $actor, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        return $this->req('POST', '/v2/bonus-credit-categories', $body, $actor, $key, $headers);
    }

    /** Categories of the fixture kingdom with this name, live or archived. */
    private function named(string $name, string $scope = 'kingdom'): array
    {
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'bonus_credit_category WHERE scope_type = ? AND name = ?' . ($scope === 'kingdom' ? ' AND scope_id IN (' . $this->w->k . ',' . $this->w->far . ')' : ''), [$scope, $name]);
    }

    private function cat(int $id): array
    {
        return (array) $this->w->row('bonus_credit_category', 'category_id', $id);
    }

    // ---- boundary --------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('createBonusCreditCategory', [], ['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'B']);
        $this->assertBoundary('setBonusCreditCategoryActive', ['bonus_credit_category_id' => $w->catOnce], ['active' => false]);
        $this->assertBoundary('setBonusCreditCategoryActive', ['bonus_credit_category_id' => $w->catArchived], ['active' => true]);
        $this->assertSame([], $this->named($w->tag . 'B'));
    }

    // ---- create ----------------------------------------------------------------------------------------------------

    public function testADefinerCreatesAKingdomCategory(): void
    {
        $w = $this->w;
        $name = $w->tag . ' New   credit';
        $r = $this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $name, 'description' => 'For helping.', 'default_credits' => 1.5, 'repeatable' => true], $w->definer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCreditCategoryResult');
        $data = $this->json($r)['data'];
        $this->assertFalse($data['restored']);
        $id = (int) $data['bonus_credit_category_id'];
        $this->assertSame($id, (int) $data['category']['bonus_credit_category_id']);
        $this->assertSame($w->tag . ' New credit', $data['category']['name'], 'whitespace is collapsed, as the website does');
        $this->assertSame(1.5, (float) $data['category']['default_credits']);
        $this->assertTrue($data['category']['repeatable']);
        $this->assertSame('manual', $data['category']['source_type']);
        $this->assertNull($data['category']['source_id']);
        $this->assertSame('/api/v2/bonus-credit-categories?scope_type=kingdom&scope_id=' . $w->k, $this->header($r, 'Location'));
        $row = $this->cat($id);
        $this->assertSame((string) $w->k, (string) $row['scope_id']);
        $this->assertSame((string) $w->definer, (string) $row['created_by']);
        $this->assertSame('manual', $row['source_type']);
        $this->assertSame('0', (string) $row['source_id']);
        $this->assertCount(1, $w->dangerAudit('createCategory', 'Kingdom', $w->k));
    }

    public function testTheSameNameAgainRestoresAnArchivedCategory(): void
    {
        $w = $this->w;
        $r = $this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Archived', 'default_credits' => 3], $w->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $data = $this->json($r)['data'];
        $this->assertTrue($data['restored']);
        $this->assertSame($w->catArchived, (int) $data['bonus_credit_category_id']);
        $this->assertNull($data['category']['archived_at']);
        $this->assertSame('', (string) $this->header($r, 'Location'));
        $this->assertNull($this->cat($w->catArchived)['archived_at']);
        $this->assertSame('3.00', (string) $this->cat($w->catArchived)['default_credits']);
        // A live name is a duplicate.
        $this->assertProblem($this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Once'], $w->definer), 409, 'conflict');
        $this->assertCount(1, $this->named($w->tag . 'Once'));
    }

    public function testAnArchivedSourceCategoryIsNeverRestoredOrChangedByHand(): void
    {
        $w = $this->w;
        $before = $this->cat($w->catSource);
        $r = $this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Survey', 'default_credits' => 10, 'repeatable' => true], $w->definer);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame($before, $this->cat($w->catSource));
        $this->assertCount(1, $this->named($w->tag . 'Survey'));
    }

    public function testNoCallerPicksTheSourceOrTheAuthor(): void
    {
        $w = $this->w;
        $base = ['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Src'];
        foreach (['source_type' => 'survey', 'source_id' => 5, 'created_by' => $w->farDefiner, 'bonus_credit_category_id' => $w->catOnce, 'archived_at' => null] as $prop => $value) {
            $r = $this->create($base + [$prop => $value], $w->definer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.' . $prop, array_column($this->json($r)['errors'] ?? [], 'field'), $prop);
        }
        $this->assertSame([], $this->named($w->tag . 'Src'));
    }

    public function testCrossTenantAndLowerAuthorityAreRefusedAndWriteNothing(): void
    {
        $w = $this->w;
        $body = ['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Nope'];
        foreach (['far kingdom definer' => $w->farDefiner, 'kingdom edit officer' => $w->editor, 'granter' => $w->granter, 'park officer' => $w->parkOfficer, 'stranger' => $w->stranger] as $who => $actor) {
            $this->assertProblem($this->create($body, $actor), 403, 'forbidden');
            $this->assertSame([], $this->named($w->tag . 'Nope'), $who);
        }
        // The principality's credits are not the far kingdom's either.
        $this->assertProblem($this->create(['scope_id' => $w->prin] + $body, $w->farDefiner), 403, 'forbidden');
        // A kingdom that does not exist is 403 to anyone who is not an admin.
        $this->assertProblem($this->create(['scope_id' => 2147000000] + $body, $w->definer), 403, 'forbidden');
        $this->assertSame([], $this->named($w->tag . 'Nope'));
    }

    public function testAmtgardWideCategoriesNeedAnAdminWithAdminWrite(): void
    {
        $w = $this->w;
        $body = ['scope_type' => 'ork', 'name' => $w->tag . 'Wide'];
        $this->assertProblem($this->create($body, $w->definer), 403, 'forbidden');
        $this->assertProblem($this->create($body, $w->admin), 403, 'forbidden');
        $this->assertSame([], $this->named($w->tag . 'Wide', 'ork'));
        $admin = ['key_type' => 'secret', 'scopes' => ['credits:write', 'admin:write']];
        $r = $this->create($body, $w->admin, $admin);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('ork', $this->json($r)['data']['category']['scope_type']);
        $this->assertNull($this->json($r)['data']['category']['scope_id']);
        $this->assertSame('/api/v2/bonus-credit-categories?scope_type=ork', $this->header($r, 'Location'));
        $this->assertCount(1, $this->named($w->tag . 'Wide', 'ork'));
        // A kingdom that does not exist, to an admin: 422 on the scope.
        $r = $this->create(['scope_type' => 'kingdom', 'scope_id' => 2147000000, 'name' => $w->tag . 'Ghost'], $w->admin, $admin);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.scope_id'], array_column($this->json($r)['errors'], 'field'));
    }

    public function testInvalidBodies(): void
    {
        $w = $this->w;
        $k = ['scope_type' => 'kingdom', 'scope_id' => $w->k];
        $cases = [
            'kingdom without scope_id' => [['scope_type' => 'kingdom', 'name' => $w->tag . 'V'], 'body.scope_id'],
            'ork with scope_id' => [['scope_type' => 'ork', 'scope_id' => $w->k, 'name' => $w->tag . 'V'], 'body.scope_id'],
            'park scope' => [['scope_type' => 'park', 'scope_id' => $w->park, 'name' => $w->tag . 'V'], 'body.scope_type'],
            'blank name' => [$k + ['name' => '   '], 'body.name'],
            'long name' => [$k + ['name' => str_repeat('n', 101)], 'body.name'],
            'not a quarter' => [$k + ['name' => $w->tag . 'V', 'default_credits' => 0.3], 'body.default_credits'],
            'too many' => [$k + ['name' => $w->tag . 'V', 'default_credits' => 11], 'body.default_credits'],
            'long description' => [$k + ['name' => $w->tag . 'V', 'description' => str_repeat('d', 501)], 'body.description'],
        ];
        foreach ($cases as $label => [$body, $field]) {
            $r = $this->create($body, $w->definer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), $label . ': ' . $r->body);
        }
        $this->assertSame([], $this->named($w->tag . 'V'));
    }

    public function testAReplayCreatesOneCategory(): void
    {
        $w = $this->w;
        $body = ['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Replay'];
        $h = ['Idempotency-Key' => 'w22-cat-' . $w->tag];
        $first = $this->create($body, $w->definer, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $second = $this->create($body, $w->definer, null, $h);
        $this->assertSame(201, $second->status, (string) $second->body);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data']['bonus_credit_category_id'], $this->json($second)['data']['bonus_credit_category_id']);
        $this->assertCount(1, $this->named($w->tag . 'Replay'));
        // Without a key a retry is the duplicate-name 409, still one row.
        $this->assertProblem($this->create($body, $w->definer), 409, 'conflict');
        $this->assertCount(1, $this->named($w->tag . 'Replay'));
    }

    // ---- archive and restore ---------------------------------------------------------------------------------------

    public function testADefinerArchivesAndRestores(): void
    {
        $w = $this->w;
        $r = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catOnce}/active", ['active' => false], $w->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCreditCategory');
        $this->assertNotNull($this->json($r)['data']['archived_at']);
        $archivedAt = $this->cat($w->catOnce)['archived_at'];
        $this->assertNotNull($archivedAt);
        $this->assertSame((string) $w->definer, (string) $this->cat($w->catOnce)['archived_by']);
        // Again: a no-op, the same time, one audit row.
        $again = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catOnce}/active", ['active' => false], $w->definer);
        $this->assertSame(200, $again->status);
        $this->assertSame($archivedAt, $this->cat($w->catOnce)['archived_at']);
        $this->assertCount(1, $w->dangerAudit('archiveCategory', 'Kingdom', $w->k));
        $r = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catOnce}/active", ['active' => true], $w->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNull($this->json($r)['data']['archived_at']);
        $this->assertNull($this->cat($w->catOnce)['archived_at']);
        $this->assertCount(1, $w->dangerAudit('restoreCategory', 'Kingdom', $w->k));
    }

    public function testArchiveRefusalsChangeNothing(): void
    {
        $w = $this->w;
        $live = $this->cat($w->catOnce);
        $archived = $this->cat($w->catArchived);
        foreach (['far kingdom definer' => $w->farDefiner, 'kingdom edit officer' => $w->editor, 'granter' => $w->granter, 'park officer' => $w->parkOfficer, 'stranger' => $w->stranger] as $who => $actor) {
            $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/{$w->catOnce}/active", ['active' => false], $actor), 403, 'forbidden');
            $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/{$w->catArchived}/active", ['active' => true], $actor), 403, 'forbidden');
            $this->assertSame($live, $this->cat($w->catOnce), $who);
            $this->assertSame($archived, $this->cat($w->catArchived), $who);
        }
        // The other kingdom's category, and an Amtgard-wide one, are not the definer's.
        $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/{$w->catFar}/active", ['active' => false], $w->definer), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/{$w->catOrk}/active", ['active' => false], $w->definer), 403, 'forbidden');
        $this->assertNull($this->cat($w->catFar)['archived_at']);
        $this->assertNull($this->cat($w->catOrk)['archived_at']);
        $this->assertProblem($this->req('PUT', '/v2/bonus-credit-categories/2147000000/active', ['active' => false], $w->definer), 404, 'not_found');
        // An admin without admin:write is refused; with it, the Amtgard-wide category archives.
        $this->assertProblem($this->req('PUT', "/v2/bonus-credit-categories/{$w->catOrk}/active", ['active' => false], $w->admin), 403, 'forbidden');
        $r = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catOrk}/active", ['active' => false], $w->admin, ['key_type' => 'secret', 'scopes' => ['credits:write', 'admin:write']]);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    public function testARepeatedRestoreIsOneChange(): void
    {
        $w = $this->w;
        $first = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catArchived}/active", ['active' => true], $w->definer);
        $this->assertSame(200, $first->status, (string) $first->body);
        $second = $this->req('PUT', "/v2/bonus-credit-categories/{$w->catArchived}/active", ['active' => true], $w->definer);
        $this->assertSame(200, $second->status, (string) $second->body);
        $this->assertCount(1, $w->dangerAudit('restoreCategory', 'Kingdom', $w->k));
    }

    // ---- acting key ------------------------------------------------------------------------------------------------

    public function testAnActingKeyCreatesAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['credits:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->definer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        // DangerAudit reads its actor from $_SESSION, which an earlier test's Bearer check filled in this one PHP process; an
        // acting key never sets it (no IsAuthorized), so in a real request it is empty and the domain's by_whom_id names the owner.
        unset($_SESSION['is_authorized_mundane_id']);
        $r = $this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Acting'], null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = (int) $this->json($r)['data']['bonus_credit_category_id'];
        $this->assertSame((string) $w->definer, (string) $this->cat($id)['created_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->definer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createBonusCreditCategory', $audit[0]['operation']);
        $danger = $w->dangerAudit('createCategory', 'Kingdom', $w->k);
        $this->assertSame((string) $w->definer, (string) $danger[0]['by_whom_id']);
        $far = ['owner_mundane_id' => $w->farDefiner] + $key;
        $this->assertProblem($this->create(['scope_type' => 'kingdom', 'scope_id' => $w->k, 'name' => $w->tag . 'Acting2'], null, $far), 403, 'forbidden');
        $this->assertSame([], $this->named($w->tag . 'Acting2'));
    }
}

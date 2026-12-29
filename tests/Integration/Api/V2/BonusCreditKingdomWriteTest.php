<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W22WriteFixture.php';

/**
 * W-22.2 (Bonus credits write II): a kingdom's adoptions, outside-credit setting and granters, through the real kernel
 * and the compiled routes (run `php tools/api-spec/build.php` first). Every refusal asserts that no fixture row changed.
 */
final class BonusCreditKingdomWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['credits:write']];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['credits:write', 'admin:write']];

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

    private function adoption(int $kingdom, int $category): ?array
    {
        $r = $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'bonus_credit_adoption WHERE kingdom_id = ? AND category_id = ?', [$kingdom, $category]);
        return $r[0] ?? null;
    }

    private function setting(int $kingdom): ?array
    {
        return $this->w->row('bonus_credit_kingdom_setting', 'kingdom_id', $kingdom);
    }

    /** @return list<array<string,mixed>> */
    private function granters(int $kingdom): array
    {
        return $this->w->rows('SELECT * FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ? ORDER BY granter_id', [$kingdom]);
    }

    private function granterRowOf(int $player): int
    {
        return (int) $this->w->value('SELECT granter_id FROM ' . DB_PREFIX . 'bonus_credit_granter WHERE kingdom_id = ? AND mundane_id = ?', [$this->w->k, $player]);
    }

    // ---- boundary --------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('setKingdomBonusCreditAdoption', ['kingdom_id' => $w->k, 'bonus_credit_category_id' => $w->catOrk]);
        $this->assertBoundary('deleteKingdomBonusCreditAdoption', ['kingdom_id' => $w->k, 'bonus_credit_category_id' => $w->catOrk]);
        $this->assertBoundary('setKingdomBonusCreditOutsideSetting', ['kingdom_id' => $w->k], ['accepts_outside' => false]);
        $this->assertBoundary('createKingdomBonusCreditGranter', ['kingdom_id' => $w->k], ['player_id' => $w->target]);
        $this->assertBoundary('deleteKingdomBonusCreditGranter', ['kingdom_id' => $w->k, 'granter_id' => $this->granterRowOf($w->granter)]);
        $this->assertNull($this->adoption($w->k, $w->catOrk));
        $this->assertNull($this->setting($w->k));
        $this->assertCount(1, $this->granters($w->k));
    }

    // ---- adoptions -------------------------------------------------------------------------------------------------

    public function testADefinerAdoptsAndWithdrawsAnAmtgardWideCredit(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/{$w->catOrk}";
        $r = $this->req('PUT', $path, null, $w->definer);
        $this->assertSame(204, $r->status, (string) $r->body);
        $row = $this->adoption($w->k, $w->catOrk);
        $this->assertSame((string) $w->definer, (string) $row['adopted_by']);
        $this->assertNull($row['withdrawn_at']);
        // Again: nothing changes (one row, one audit).
        $this->assertSame(204, $this->req('PUT', $path, null, $w->definer)->status);
        $this->assertSame($row, $this->adoption($w->k, $w->catOrk));
        $this->assertCount(1, $w->dangerAudit('adopt', 'Kingdom', $w->k));
        // The category is now offered at the kingdom's parks.
        $offered = $this->call('GET', '/v2/bonus-credit-categories', ['key' => ['key_type' => 'secret', 'scopes' => ['credits:read']], 'actor' => $w->parkOfficer, 'query' => ['scope_type' => 'park', 'scope_id' => $w->park]]);
        $this->assertContains($w->catOrk, array_map('intval', array_column($this->json($offered)['data'], 'bonus_credit_category_id')));

        $this->assertSame(204, $this->req('DELETE', $path, null, $w->definer)->status);
        $this->assertNotNull($this->adoption($w->k, $w->catOrk)['withdrawn_at']);
        $this->assertSame((string) $w->definer, (string) $this->adoption($w->k, $w->catOrk)['withdrawn_by']);
        $this->assertSame(204, $this->req('DELETE', $path, null, $w->definer)->status, 'withdrawing again changes nothing');
        $this->assertCount(1, $w->dangerAudit('withdraw', 'Kingdom', $w->k));
        // Withdrawing what was never adopted is a no-op too.
        $this->assertSame(204, $this->req('DELETE', "/v2/kingdoms/{$w->far}/bonus-credit-adoptions/{$w->catOrk}", null, $w->farDefiner)->status);
        $this->assertNull($this->adoption($w->far, $w->catOrk));
    }

    public function testOnlyAmtgardWideLiveCategoriesCanBeAdopted(): void
    {
        $w = $this->w;
        foreach (['another kingdom\'s category' => $w->catFar, 'its own category' => $w->catOnce, 'unknown' => 2147000000] as $label => $cat) {
            $this->assertProblem($this->req('PUT', "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/$cat", null, $w->definer), 404, 'not_found');
            $this->assertNull($this->adoption($w->k, $cat), $label);
        }
        $archived = $w->category(['name' => $w->tag . 'OrkOld', 'scope_type' => 'ork', 'scope_id' => 0, 'archived_at' => '2026-11-01 00:00:00']);
        $this->assertProblem($this->req('PUT', "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/$archived", null, $w->definer), 409, 'conflict');
        $this->assertNull($this->adoption($w->k, $archived));
    }

    public function testAdoptionRefusalsChangeNothing(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/{$w->catOrk}";
        foreach (['far definer' => $w->farDefiner, 'kingdom edit' => $w->editor, 'granter' => $w->granter, 'park officer' => $w->parkOfficer, 'stranger' => $w->stranger] as $who => $actor) {
            $this->assertProblem($this->req('PUT', $path, null, $actor), 403, 'forbidden');
            $this->assertNull($this->adoption($w->k, $w->catOrk), $who);
        }
        // A refused caller learns nothing about the category: a kingdom's own category is 403 to them too.
        $this->assertProblem($this->req('PUT', "/v2/kingdoms/{$w->k}/bonus-credit-adoptions/{$w->catOnce}", null, $w->farDefiner), 403, 'forbidden');
        $this->assertProblem($this->req('PUT', "/v2/kingdoms/2147000000/bonus-credit-adoptions/{$w->catOrk}", null, $w->definer), 403, 'forbidden');
        // An existing adoption survives a far officer's withdrawal.
        $this->assertSame(204, $this->req('PUT', $path, null, $w->definer)->status);
        $this->assertProblem($this->req('DELETE', $path, null, $w->farDefiner), 403, 'forbidden');
        $this->assertNull($this->adoption($w->k, $w->catOrk)['withdrawn_at']);
        // An ORK admin acts for any kingdom, with admin:write only.
        $this->assertProblem($this->req('PUT', "/v2/kingdoms/{$w->far}/bonus-credit-adoptions/{$w->catOrk}", null, $w->admin), 403, 'forbidden');
        $this->assertNull($this->adoption($w->far, $w->catOrk));
        $this->assertSame(204, $this->req('PUT', "/v2/kingdoms/{$w->far}/bonus-credit-adoptions/{$w->catOrk}", null, $w->admin, self::ADMIN_KEY)->status);
        $this->assertSame((string) $w->admin, (string) $this->adoption($w->far, $w->catOrk)['adopted_by']);
        $this->assertProblem($this->req('PUT', "/v2/kingdoms/2147000000/bonus-credit-adoptions/{$w->catOrk}", null, $w->admin, self::ADMIN_KEY), 404, 'not_found');
    }

    // ---- outside-credit setting ------------------------------------------------------------------------------------

    public function testADefinerSetsTheOutsideSetting(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-outside-setting";
        $r = $this->req('PUT', $path, ['accepts_outside' => false], $w->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusOutsideSetting');
        $data = $this->json($r)['data'];
        $this->assertFalse($data['effective']);
        $this->assertSame('own', $data['source']);
        $this->assertFalse($data['accepts_outside']);
        $this->assertSame($w->definer, (int) $data['updated_by']);
        $this->assertSame('0', (string) $this->setting($w->k)['accepts_outside']);
        // The principality follows its parent.
        $prin = $this->call('GET', "/v2/kingdoms/{$w->prin}/bonus-credit-outside-setting", ['key' => ['key_type' => 'secret', 'scopes' => ['credits:read']], 'actor' => $w->definer]);
        $this->assertSame('inherited', $this->json($prin)['data']['source']);
        $this->assertFalse($this->json($prin)['data']['effective']);
        // The same answer again changes nothing.
        $this->assertSame(200, $this->req('PUT', $path, ['accepts_outside' => false], $w->definer)->status);
        $this->assertCount(1, $w->dangerAudit('setAcceptsOutside', 'Kingdom', $w->k));
        $this->assertSame(200, $this->req('PUT', $path, ['accepts_outside' => true], $w->definer)->status);
        $this->assertSame('1', (string) $this->setting($w->k)['accepts_outside']);
        // The default is yes, so a kingdom with no row saying yes writes nothing.
        $this->assertSame(200, $this->req('PUT', "/v2/kingdoms/{$w->far}/bonus-credit-outside-setting", ['accepts_outside' => true], $w->farDefiner)->status);
        $this->assertNull($this->setting($w->far));
    }

    public function testOutsideSettingRefusalsChangeNothing(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-outside-setting";
        foreach (['far definer' => $w->farDefiner, 'kingdom edit' => $w->editor, 'granter' => $w->granter, 'park officer' => $w->parkOfficer, 'stranger' => $w->stranger, 'admin without admin:write' => $w->admin] as $who => $actor) {
            $this->assertProblem($this->req('PUT', $path, ['accepts_outside' => false], $actor), 403, 'forbidden');
            $this->assertNull($this->setting($w->k), $who);
        }
        foreach ([[], ['accepts_outside' => 'no'], ['accepts_outside' => null]] as $body) {
            $this->assertProblem($this->req('PUT', $path, $body, $w->definer), 422, 'validation_failed');
        }
        $this->assertNull($this->setting($w->k));
        $this->assertProblem($this->req('PUT', '/v2/kingdoms/2147000000/bonus-credit-outside-setting', ['accepts_outside' => false], $w->admin, self::ADMIN_KEY), 404, 'not_found');
        $r = $this->req('PUT', $path, ['accepts_outside' => false], $w->admin, self::ADMIN_KEY);
        $this->assertSame(200, $r->status, (string) $r->body);
    }

    // ---- granters --------------------------------------------------------------------------------------------------

    public function testADefinerNamesGranters(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-granters";
        $r = $this->req('POST', $path, ['player_id' => $w->target], $w->definer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusGranter');
        $this->assertSame("/api/v2/kingdoms/{$w->k}/bonus-credit-granters", $this->header($r, 'Location'));
        $data = $this->json($r)['data'];
        $this->assertSame($w->target, (int) $data['player_id']);
        $this->assertTrue($data['all_credits']);
        $this->assertSame($w->definer, (int) $data['added_by']);
        $id = (int) $data['granter_id'];
        $this->assertSame($id, $this->granterRowOf($w->target));
        // Again, and a per-category appointment under it: the all-credits row, 200, nothing new.
        foreach ([['player_id' => $w->target], ['player_id' => $w->target, 'bonus_credit_category_id' => $w->catOnce]] as $body) {
            $again = $this->req('POST', $path, $body, $w->definer);
            $this->assertSame(200, $again->status, (string) $again->body);
            $this->assertSame($id, (int) $this->json($again)['data']['granter_id']);
        }
        $this->assertCount(2, $this->granters($w->k));
        // One category (its own, or an adopted Amtgard-wide one).
        $one = $this->req('POST', $path, ['player_id' => $w->target2, 'bonus_credit_category_id' => $w->catOnce], $w->definer);
        $this->assertSame(201, $one->status, (string) $one->body);
        $this->assertFalse($this->json($one)['data']['all_credits']);
        $this->assertSame($w->catOnce, (int) $this->json($one)['data']['bonus_credit_category_id']);
        $this->assertCount(2, $w->dangerAudit('addGranter', 'Kingdom', $w->k));
    }

    public function testGranterRefusalsChangeNothing(): void
    {
        $w = $this->w;
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-granters";
        foreach (['far definer' => $w->farDefiner, 'kingdom edit' => $w->editor, 'granter' => $w->granter, 'park officer' => $w->parkOfficer, 'stranger' => $w->stranger, 'admin without admin:write' => $w->admin] as $who => $actor) {
            $this->assertProblem($this->req('POST', $path, ['player_id' => $w->target], $actor), 403, 'forbidden');
            $this->assertCount(1, $this->granters($w->k), $who);
        }
        // No one names themself: a granter row would outlast the office.
        $this->assertProblem($this->req('POST', $path, ['player_id' => $w->definer], $w->definer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', "/v2/kingdoms/{$w->far}/bonus-credit-granters", ['player_id' => $w->admin], $w->admin, self::ADMIN_KEY), 403, 'forbidden');
        // Another kingdom's category, an unadopted Amtgard-wide one, an unknown player: 422 on the field.
        foreach ([
            [['player_id' => $w->target, 'bonus_credit_category_id' => $w->catFar], 'body.bonus_credit_category_id'],
            [['player_id' => $w->target, 'bonus_credit_category_id' => $w->catOrk], 'body.bonus_credit_category_id'],
            [['player_id' => 2147000000], 'body.player_id'],
        ] as [$body, $field]) {
            $r = $this->req('POST', $path, $body, $w->definer);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame([$field], array_column($this->json($r)['errors'], 'field'));
        }
        // A Legend is refused.
        $legend = $w->person($w->k, $w->park, 'Legend');
        $w->fx->updatePlayer($legend, ['is_legend' => 1]);
        $this->assertProblem($this->req('POST', $path, ['player_id' => $legend], $w->definer), 403, 'forbidden');
        // Nobody names a granter by body: the appointing officer is the caller.
        $this->assertProblem($this->req('POST', $path, ['player_id' => $w->target, 'added_by' => $w->farDefiner], $w->definer), 422, 'validation_failed');
        $this->assertCount(1, $this->granters($w->k));
        $this->assertProblem($this->req('POST', '/v2/kingdoms/2147000000/bonus-credit-granters', ['player_id' => $w->target], $w->definer), 403, 'forbidden');
        $this->assertProblem($this->req('POST', '/v2/kingdoms/2147000000/bonus-credit-granters', ['player_id' => $w->target], $w->admin, self::ADMIN_KEY), 404, 'not_found');
    }

    public function testAGranterReplayIsOneRow(): void
    {
        $w = $this->w;
        $h = ['Idempotency-Key' => 'w22-granter-' . $w->tag];
        $path = "/v2/kingdoms/{$w->k}/bonus-credit-granters";
        $first = $this->req('POST', $path, ['player_id' => $w->target], $w->definer, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $second = $this->req('POST', $path, ['player_id' => $w->target], $w->definer, null, $h);
        $this->assertSame(201, $second->status);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertCount(2, $this->granters($w->k));
        $this->assertCount(1, $w->dangerAudit('addGranter', 'Kingdom', $w->k));
    }

    public function testADefinerRemovesAGranter(): void
    {
        $w = $this->w;
        $g = $this->granterRowOf($w->granter);
        // Cross-tenant first: nothing is removed.
        $this->assertProblem($this->req('DELETE', "/v2/kingdoms/{$w->k}/bonus-credit-granters/$g", null, $w->farDefiner), 403, 'forbidden');
        $this->assertProblem($this->req('DELETE', "/v2/kingdoms/{$w->far}/bonus-credit-granters/$g", null, $w->farDefiner), 404, 'not_found');
        foreach ([$w->editor, $w->granter, $w->parkOfficer, $w->stranger, $w->admin] as $actor) {
            $this->assertProblem($this->req('DELETE', "/v2/kingdoms/{$w->k}/bonus-credit-granters/$g", null, $actor), 403, $actor === $w->admin ? 'insufficient_scope' : 'forbidden');
        }
        $this->assertProblem($this->req('DELETE', "/v2/kingdoms/{$w->k}/bonus-credit-granters/2147000000", null, $w->definer), 404, 'not_found');
        $this->assertSame($g, $this->granterRowOf($w->granter));

        $this->assertSame(204, $this->req('DELETE', "/v2/kingdoms/{$w->k}/bonus-credit-granters/$g", null, $w->definer)->status);
        $this->assertSame(0, $this->granterRowOf($w->granter));
        $this->assertCount(1, $w->dangerAudit('removeGranter', 'Kingdom', $w->k));
        $this->assertProblem($this->req('DELETE', "/v2/kingdoms/{$w->k}/bonus-credit-granters/$g", null, $w->definer), 404, 'not_found');
    }

    // ---- acting key ------------------------------------------------------------------------------------------------

    public function testAnActingKeyNamesAGranterAsItsOwner(): void
    {
        $w = $this->w;
        $key = ['key_type' => 'secret', 'scopes' => ['credits:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->definer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        unset($_SESSION['is_authorized_mundane_id']); // see BonusCreditCategoriesWriteTest::testAnActingKeyCreatesAsItsOwner
        $r = $this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->target], null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame((string) $w->definer, (string) $this->granters($w->k)[1]['added_by']);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->definer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('createKingdomBonusCreditGranter', $audit[0]['operation']);
        $this->assertSame((string) $w->definer, (string) $w->dangerAudit('addGranter', 'Kingdom', $w->k)[0]['by_whom_id']);
        // The owner's key cannot name the owner either.
        $this->assertProblem($this->req('POST', "/v2/kingdoms/{$w->k}/bonus-credit-granters", ['player_id' => $w->definer], null, $key), 403, 'forbidden');
        $this->assertCount(2, $this->granters($w->k));
    }
}

<?php

declare(strict_types=1);

/**
 * W-24: the identity provider links an ORK player to one of its accounts by a mailbox challenge
 * (POST /v2/idp/claims, POST /v2/idp/claims/verify). Run `php tools/api-spec/build.php` first.
 *
 * No test reaches `Mail` or the IdP's nonce endpoint (P3-19): the claim route is exercised through a stub domain
 * (`IdpIntegration::BeginClaimOrkMail` replaced), and in this environment the real route answers 503 because outbound
 * mail is not configured. The verify route runs the real domain against seeded `ork_idp_mailbox_challenge` rows.
 * Every count is scoped to this test's players and IdP user ids.
 */
final class IdpClaimsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['idp:integration']];
    private const VERIFY = '/v2/idp/claims/verify';
    private const CLAIM = '/v2/idp/claims';

    private ApiFactsFixture $fx;
    private string $tag;
    private int $p1;
    private int $p2;
    private int $legend;
    private string $u;
    private string $v;
    /** @var list<string> */
    private array $idpIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = bin2hex(random_bytes(4));
        $k = $this->fx->firstKingdomId();
        $park = $this->fx->firstParkId($k);
        $mk = fn (string $s, array $more = []): int => $this->fx->player([
            'persona' => "W24 $s {$this->tag}", 'email' => "w24-$s-{$this->tag}@example.invalid", 'park_id' => $park, 'kingdom_id' => $k,
        ] + $more);
        $this->p1 = $mk('one');
        $this->p2 = $mk('two');
        $this->legend = $mk('legend', ['is_legend' => 1, 'legend_year' => 2020]);
        $this->u = $this->idp('u');
        $this->v = $this->idp('v');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            foreach ($this->idpIds as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE idp_user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id = ?')->execute([$id]);
            }
            foreach ([$this->p1, $this->p2, $this->legend] as $p) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE mundane_id = ?')->execute([$p]);
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_auth WHERE mundane_id = ?')->execute([$p]);
            }
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------

    private function idp(string $s): string
    {
        $id = "w24-$s-{$this->tag}";
        $this->idpIds[] = $id;
        return $id;
    }

    private static function code(string $seed): string
    {
        return strtoupper(substr(str_pad(preg_replace('/[^A-Za-z0-9]/', '', $seed), 16, 'Q'), 0, 16));
    }

    /** A claim challenge as the domain writes one (PHP clock, as `IdpIntegration` compares). */
    private function challenge(string $idp, int $player, string $code, int $attempts = 0, int $ttl = 600): string
    {
        $id = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0x7fffffff), random_int(0, 0xffffffffff));
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'idp_mailbox_challenge (id, purpose, idp_user_id, mundane_id, code_hash, sent_to_hash, send_count, attempts, expires_at, consumed_at, created_at)'
            . " VALUES (?, 'claim_ork', ?, ?, ?, ?, 1, ?, ?, NULL, ?)"
        )->execute([$id, $idp, $player, password_hash($code, PASSWORD_BCRYPT, ['cost' => 4]), hash('sha256', "w24-$player"), $attempts, date('Y-m-d H:i:s', time() + $ttl), date('Y-m-d H:i:s', time() - 5)]);
        return $id;
    }

    /** @return array{attempts:int,consumed:bool} */
    private function state(string $challengeId): array
    {
        $st = $this->pdo->prepare('SELECT attempts, consumed_at FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE id = ?');
        $st->execute([$challengeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return ['attempts' => (int) $row['attempts'], 'consumed' => $row['consumed_at'] !== null];
    }

    /** @return list<int> players linked to an IdP user id */
    private function linkedTo(string $idp): array
    {
        $st = $this->pdo->prepare('SELECT mundane_id FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id = ? ORDER BY mundane_id');
        $st->execute([$idp]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> IdP user ids linked to a player */
    private function linksOf(int $player): array
    {
        $st = $this->pdo->prepare('SELECT idp_user_id FROM ' . DB_PREFIX . 'idp_auth WHERE mundane_id = ? ORDER BY idp_user_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    private function link(string $idp, int $player): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "idp_auth (mundane_id, idp_user_id, access_token, refresh_token, created_at) VALUES (?, ?, '', '', NOW())")->execute([$player, $idp]);
    }

    private function verify(array $body, array $more = [], array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', self::VERIFY, ['key' => $key, 'body' => $body] + $more);
    }

    private function body(string $idp, int $player, string $code): array
    {
        return ['idp_user_id' => $idp, 'player_id' => $player, 'code' => $code];
    }

    /** Every refusal of a claim code is this one answer, whatever the reason. */
    private function assertRefused(\Ork\Api\Kernel\Response $r, string $why = ''): void
    {
        $this->assertSame(422, $r->status, $why . ' ' . $r->body);
        $this->assertProblem($r, 422, 'validation_failed');
        $j = $this->json($r);
        $this->assertSame('The code was not accepted.', $j['detail'] ?? null, $why . ' ' . $r->body);
        $this->assertSame([['field' => 'body.code', 'code' => 'not_accepted', 'message' => 'The code was not accepted.']], $j['errors'] ?? null, $why . ' ' . $r->body);
    }

    /** A wrapper whose IdP and mail are "configured", with the domain's claim call replaced. */
    private function stubbed(array $answer, float $floor = 0.0): ApiDataIdp
    {
        $integration = new class ($answer) extends IdpIntegration {
            public int $calls = 0;

            public function __construct(private array $answer)
            {
                parent::__construct();
            }

            public function BeginClaimOrkMail($request): array
            {
                $this->calls++;
                return $this->answer;
            }
        };
        return new class ($integration, $floor) extends ApiDataIdp {
            public function __construct(public IdpIntegration $stub, private float $floor)
            {
                parent::__construct();
            }

            protected function ready(): bool
            {
                return true;
            }

            protected function integration(): IdpIntegration
            {
                return $this->stub;
            }

            protected function accepted_floor(): float
            {
                return $this->floor;
            }
        };
    }

    /** Routes POST /v2/idp/claims to the real handler body with the given wrapper (the only seam: no test flag in the route). */
    private function routeClaimsThrough(ApiDataIdp $data): void
    {
        $this->kernelOverrides['handlerFactory'] = static function (array $handler) use ($data): callable {
            [$class, $method] = $handler;
            if ($class === \Ork\Api\V2\Resources\IdpResource::class && $method === 'claim') {
                $via = new ReflectionMethod($class, 'claimVia');
                return static fn ($request, $ctx) => $via->invoke(null, $request, $ctx, $data);
            }
            return [new $class(), $method];
        };
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $code = self::code('boundary' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $this->assertBoundary('verifyIdpClaim', [], $this->body($this->u, $this->p1, $code));
        $this->assertBoundary('createIdpClaim', [], ['send_nonce' => 'n-' . $this->tag . '-boundary']);
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c), 'no boundary case reached the challenge');
        $this->assertSame([], $this->linkedTo($this->u));
    }

    public function testOnlyASecretKeyHoldsTheScope(): void
    {
        $code = self::code('pub' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $pub = ['key_type' => 'publishable', 'scopes' => ['idp:integration']];
        $this->assertProblem($this->verify($this->body($this->u, $this->p1, $code), [], $pub), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', self::CLAIM, ['key' => $pub, 'body' => ['send_nonce' => 'n-' . $this->tag]]), 403, 'insufficient_scope');
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c));
        $this->assertSame([], $this->linksOf($this->p1));
    }

    public function testInvalidBodies(): void
    {
        foreach ([
            ['body.code', $this->body($this->u, $this->p1, 'SHORT')],
            ['body.code', $this->body($this->u, $this->p1, 'ABCDEFGHJKLMNP2!')],
            ['body.player_id', $this->body($this->u, 0, self::code('x'))],
            ['body.idp_user_id', $this->body('', $this->p1, self::code('x'))],
            ['body.idp_user_id', $this->body('has space', $this->p1, self::code('x'))],
            ['body.idp_user_id', $this->body(str_repeat('a', 65), $this->p1, self::code('x'))],
        ] as [$field, $body]) {
            $r = $this->verify($body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), (string) $r->body);
        }
        $r = $this->call('POST', self::CLAIM, ['key' => self::KEY, 'body' => ['send_nonce' => '']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.send_nonce', array_column($this->json($r)['errors'] ?? [], 'field'));
    }

    // ---- verify -----------------------------------------------------------------------------------------------------

    public function testTheRightCodeLinksThePlayerOnce(): void
    {
        $code = self::code('ok' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);

        $r = $this->verify($this->body($this->u, $this->p1, strtolower($code)));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'IdpClaimVerification');
        $this->assertSame(['player_id' => $this->p1, 'idp_user_id' => $this->u], $this->json($r)['data']);
        $this->assertSame([$this->p1], $this->linkedTo($this->u));
        $this->assertTrue($this->state($c)['consumed']);

        // No email in the answer, and nothing in the audit trail carries the code.
        $this->assertStringNotContainsString('@', (string) $r->body);
        $audit = $this->auditRows((string) $this->lastRequest->requestId);
        $this->assertCount(1, $audit);
        $this->assertSame('request.write', $audit[0]['event']);
        $this->assertSame('verifyIdpClaim', $audit[0]['operation']);
        $this->assertSame('0', (string) $audit[0]['actor_mundane_id'], 'the IdP acts as itself, not as a player');
        $this->assertStringNotContainsString($code, strtoupper(json_encode($audit)));
        $this->assertStringNotContainsString($this->u, json_encode($audit));

        // Replaying the code: the challenge is spent.
        $this->assertRefused($this->verify($this->body($this->u, $this->p1, $code)));
        $this->assertSame([$this->p1], $this->linkedTo($this->u));
    }

    public function testReplayWithTheSameIdempotencyKeyIsOneLink(): void
    {
        $code = self::code('idem' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $headers = ['headers' => ['Idempotency-Key' => 'w24-verify-' . $this->tag]];
        $first = $this->verify($this->body($this->u, $this->p1, $code), $headers);
        $this->assertSame(200, $first->status, (string) $first->body);
        $second = $this->verify($this->body($this->u, $this->p1, $code), $headers);
        $this->assertSame(200, $second->status, (string) $second->body);
        $this->assertSame('true', $this->header($second, 'Idempotent-Replayed'));
        $this->assertSame($this->json($first)['data'], $this->json($second)['data']);
        $this->assertSame([$this->p1], $this->linkedTo($this->u));
        $this->assertSame(1, $this->state($c)['consumed'] ? 1 : 0);
        $this->assertSame([$this->u], $this->linksOf($this->p1));
    }

    public function testWrongCodesCountAndTheCapHolds(): void
    {
        $code = self::code('cap' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        for ($i = 1; $i <= 8; $i++) {
            $this->assertRefused($this->verify($this->body($this->u, $this->p1, self::code("wrong$i" . $this->tag))));
            $this->assertSame($i, $this->state($c)['attempts']);
        }
        // Eight misses spend the challenge: even the right code is refused now, and counts no further.
        $this->assertRefused($this->verify($this->body($this->u, $this->p1, $code)));
        $this->assertSame(['attempts' => 8, 'consumed' => false], $this->state($c));
        $this->assertSame([], $this->linksOf($this->p1));
    }

    public function testAnExpiredChallengeIsRefusedAndNotCounted(): void
    {
        $code = self::code('late' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code, 0, -1);
        $this->assertRefused($this->verify($this->body($this->u, $this->p1, $code)));
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c));
        $this->assertSame([], $this->linksOf($this->p1));
    }

    /** Claiming someone else's record: another IdP account, another player, an unknown player or a Legend all get the same answer. */
    public function testCrossAccountClaimsAreRefusedAlike(): void
    {
        $code = self::code('mine' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $l = $this->challenge($this->v, $this->legend, $code);

        $this->assertRefused($this->verify($this->body($this->v, $this->p1, $code)), 'another IdP account with the code');
        $this->assertRefused($this->verify($this->body($this->u, $this->p2, $code)), 'the code against another player');
        $this->assertRefused($this->verify($this->body($this->u, 2147000000, $code)), 'an unknown player');
        $this->assertRefused($this->verify($this->body($this->v, $this->legend, $code)), 'a Legend');

        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c), 'the owner\'s challenge is untouched');
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($l), 'a Legend\'s challenge is never spent');
        $this->assertSame([], $this->linkedTo($this->v));
        $this->assertSame([], $this->linksOf($this->p1));
        $this->assertSame([], $this->linksOf($this->p2));
        $this->assertSame([], $this->linksOf($this->legend));

        // The owner still can.
        $this->assertSame(200, $this->verify($this->body($this->u, $this->p1, $code))->status);
    }

    /** Review M1: the account id is compared byte for byte, though its columns' collation ignores case. */
    public function testACaseVariantOfTheAccountIdIsRefused(): void
    {
        $code = self::code('case' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $variant = strtoupper($this->u);
        $this->assertNotSame($this->u, $variant);
        $this->assertRefused($this->verify($this->body($variant, $this->p1, $code)), 'an upper-case variant');
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c));
        $this->assertSame([], $this->linksOf($this->p1));

        // A link held under the exact id blocks its case variants too (one row per id under the unique key).
        $this->link($this->u, $this->p2);
        $c2 = $this->challenge($variant, $this->p1, $code);
        $this->assertProblem($this->verify($this->body($variant, $this->p1, $code)), 409, 'conflict');
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c2));
        $this->assertSame([], $this->linksOf($this->p1));
    }

    /** Review M3: a player suspended or banned after the code was mailed cannot complete the link. */
    public function testARestrictedPlayerIsRefusedAlike(): void
    {
        foreach (['suspended' => ['suspended' => 1], 'banned' => ['penalty_box' => 1]] as $why => $set) {
            $code = self::code($why . $this->tag);
            $c = $this->challenge($this->u, $this->p1, $code);
            $this->fx->updatePlayer($this->p1, $set);
            $this->assertRefused($this->verify($this->body($this->u, $this->p1, $code)), $why);
            $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c), $why);
            $this->assertSame([], $this->linksOf($this->p1), $why);
            $this->fx->updatePlayer($this->p1, ['suspended' => 0, 'penalty_box' => 0]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE id = ?')->execute([$c]);
        }
    }

    /** Review M5: a live challenge created in the same second as a spent one is the one checked. */
    public function testASameSecondChallengeIsNotHidden(): void
    {
        $spent = self::code('spent' . $this->tag);
        $live = self::code('live' . $this->tag);
        $a = $this->challenge($this->u, $this->p1, $spent, 8);
        $b = $this->challenge($this->u, $this->p1, $live);
        // Same created_at; the later id wins the tie whichever way the random ids fall.
        [$older, $newer] = strcmp($a, $b) < 0 ? [$a, $b] : [$b, $a];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'idp_mailbox_challenge SET attempts = 8 WHERE id = ?')->execute([$older]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'idp_mailbox_challenge SET attempts = 0 WHERE id = ?')->execute([$newer]);
        $code = $newer === $b ? $live : $spent;
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'idp_mailbox_challenge SET created_at = (SELECT created_at FROM (SELECT created_at FROM ' . DB_PREFIX . 'idp_mailbox_challenge WHERE id = ?) t) WHERE id = ?')->execute([$a, $b]);
        $data = new ApiDataIdp();
        $read = new ReflectionMethod(ApiDataIdp::class, 'open_challenge');
        $this->assertSame($newer, $read->invoke($data, $this->u, $this->p1)['id'], 'the wrapper checks the later challenge');
        // IdpIntegration::loadOpenChallenge orders by created_at alone, so on a tie the domain may check the spent row and
        // refuse (domain code, out of scope): either way the answer is the right link or the uniform refusal, never another.
        $r = $this->verify($this->body($this->u, $this->p1, $code));
        if ($r->status === 200) {
            $this->assertSame([$this->p1], $this->linkedTo($this->u));
        } else {
            $this->assertRefused($r, 'the domain checked the spent tie');
            $this->assertSame([], $this->linkedTo($this->u));
        }
    }

    /** Review M4: a website sign-in that writes the link between the domain's check and the wrapper's insert decides the answer. */
    public function testASignInRacingTheInsertIsReadBack(): void
    {
        foreach ([[$this->p1, 0], [$this->p2, 3]] as [$signedInAs, $want]) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id = ?')->execute([$this->u]);
            $code = self::code('race' . $signedInAs . $this->tag);
            $this->challenge($this->u, $this->p1, $code);
            $pdo = $this->pdo;
            $u = $this->u;
            $data = new class ($pdo, $u, $signedInAs) extends ApiDataIdp {
                public function __construct(private PDO $pdo, private string $u, private int $as)
                {
                    parent::__construct();
                }

                protected function validate_code(array $request): array
                {
                    $r = parent::validate_code($request);
                    $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "idp_auth (mundane_id, idp_user_id, access_token, refresh_token, created_at) VALUES (?, ?, '', '', NOW())")->execute([$this->as, $this->u]);
                    return $r;
                }
            };
            $res = $data->verify_claim($this->u, $this->p1, $code);
            $this->assertSame($want, $res['Status'], 'signed in as ' . $signedInAs);
            $this->assertSame([$signedInAs], $this->linkedTo($this->u));
        }
    }

    public function testOneIdpAccountLinksOnePlayer(): void
    {
        $this->link($this->u, $this->p1);
        $code = self::code('second' . $this->tag);
        $c = $this->challenge($this->u, $this->p2, $code);

        $r = $this->verify($this->body($this->u, $this->p2, $code));
        $this->assertProblem($r, 409, 'conflict');
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c), 'refused before the code is tried');
        $this->assertSame([$this->p1], $this->linkedTo($this->u));
        $this->assertSame([], $this->linksOf($this->p2));
    }

    /** The domain's design: whoever proves the mailbox takes the record over from an earlier IdP account. */
    public function testProvingTheMailboxMovesTheRecordToTheNewAccount(): void
    {
        $this->link($this->v, $this->p1);
        $code = self::code('move' . $this->tag);
        $this->challenge($this->u, $this->p1, $code);
        $this->assertSame(200, $this->verify($this->body($this->u, $this->p1, $code))->status);
        $this->assertSame([$this->u], $this->linksOf($this->p1));
        $this->assertSame([], $this->linkedTo($this->v));
    }

    /** W-24 ruling: linking is the IdP's server-to-server act, never a person's: an acting key and a Bearer session are both refused. */
    public function testAnActingKeyOrASessionIsRefused(): void
    {
        $code = self::code('act' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $acting = self::KEY + ['acts_as_owner' => 1, 'owner_mundane_id' => $this->p2];

        // idp:integration is in Scopes::ACTS_AS_OWNER_FORBIDDEN, so an acting key never holds the scope (403 insufficient_scope).
        $r = $this->verify($this->body($this->u, $this->p1, $code), [], $acting);
        $this->assertProblem($r, 403, 'insufficient_scope');

        // a signed-in session reaches the handler, which refuses it; the audited refusal names that player
        $this->assertProblem($this->verify($this->body($this->u, $this->p1, $code), ['actor' => $this->p2]), 403, 'forbidden');
        $audit = $this->auditRows((string) $this->lastRequest->requestId);
        $this->assertCount(1, $audit);
        $this->assertSame((string) $this->p2, (string) $audit[0]['actor_mundane_id'], 'the refusal names the signed-in player');
        $this->assertProblem($this->call('POST', self::CLAIM, ['key' => $acting, 'body' => ['send_nonce' => 'n-' . $this->tag]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', self::CLAIM, ['key' => self::KEY, 'actor' => $this->p2, 'body' => ['send_nonce' => 'n-' . $this->tag]]), 403, 'forbidden');

        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c));
        $this->assertSame([], $this->linksOf($this->p1));
    }

    public function testABusyClaimIsUnavailable(): void
    {
        $code = self::code('busy' . $this->tag);
        $c = $this->challenge($this->u, $this->p1, $code);
        $name = ApiNamedLock::lock_name('idpclaim:p:' . $this->p1);
        $this->assertSame(1, (int) $this->pdo->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $data = new class () extends ApiDataIdp {
                protected function lock_wait(): int
                {
                    return 0;
                }
            };
            $res = $data->verify_claim($this->u, $this->p1, $code);
            $this->assertSame(1, $res['Status']);
            $this->assertTrue($res['Busy'] ?? false);
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('$name')");
        }
        $this->assertSame(['attempts' => 0, 'consumed' => false], $this->state($c));
    }

    // ---- claim (mail a code) ----------------------------------------------------------------------------------------

    public function testHereTheClaimRouteIsUnavailableAndSendsNothing(): void
    {
        $this->assertFalse((new ReflectionMethod(ApiDataIdp::class, 'ready'))->invoke(new ApiDataIdp()), 'this environment has no outbound mail');
        $r = $this->call('POST', self::CLAIM, ['key' => self::KEY, 'body' => ['send_nonce' => 'n-' . $this->tag . '-real']]);
        $this->assertProblem($r, 503, 'unavailable');
        $this->assertSame([], $this->linksOf($this->p1));
    }

    public function testAnAcceptedNonceIs204AndAReplaySendsOnce(): void
    {
        $data = $this->stubbed(Success());
        $this->routeClaimsThrough($data);
        $opts = ['key' => self::KEY, 'body' => ['send_nonce' => 'n-' . $this->tag . '-ok'], 'headers' => ['Idempotency-Key' => 'w24-claim-' . $this->tag]];

        $r = $this->call('POST', self::CLAIM, $opts);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('', (string) $r->body);
        $this->assertCount(1, $this->auditRows((string) $this->lastRequest->requestId));
        $again = $this->call('POST', self::CLAIM, $opts);
        $this->assertSame(204, $again->status);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame(1, $data->stub->calls, 'one domain call: a retry mails nothing twice');
        $this->assertSame([], $this->auditRows((string) $this->lastRequest->requestId), 'a replay is not audited again');
    }

    public function testARejectedNonceIs422AndActorsNeverReachTheDomain(): void
    {
        $data = $this->stubbed(NoAuthorization());
        $this->routeClaimsThrough($data);
        $r = $this->call('POST', self::CLAIM, ['key' => self::KEY, 'body' => ['send_nonce' => 'n-' . $this->tag . '-bad']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.send_nonce'], array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertSame(1, $data->stub->calls);

        $acting = self::KEY + ['acts_as_owner' => 1, 'owner_mundane_id' => $this->p2];
        $this->assertProblem($this->call('POST', self::CLAIM, ['key' => $acting, 'body' => ['send_nonce' => 'n-' . $this->tag]]), 403, 'insufficient_scope');
        $this->assertSame(1, $data->stub->calls, 'an acting key never reaches the domain');
    }

    public function testAnAcceptedNonceTakesAtLeastTheFloor(): void
    {
        $ok = $this->stubbed(Success(), 0.25);
        $t = microtime(true);
        $this->assertSame(0, $ok->begin_claim('n-' . $this->tag)['Status']);
        $this->assertGreaterThanOrEqual(0.24, microtime(true) - $t, 'a mailed and a skipped player look alike in time');

        $bad = $this->stubbed(NoAuthorization(), 0.25);
        $this->assertSame(4, $bad->begin_claim('n-' . $this->tag)['Status']);
    }

    /**
     * CL-P3D item 4 (W-24 gate note): an accepted claim that took longer than the floor is logged, since its time may then tell
     * a mailed player from a skipped one; the line names neither the nonce nor a player. One within the floor logs nothing.
     */
    public function testAClaimThatOverrunsTheFloorIsLogged(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'idplog');
        $was = ini_set('error_log', $log);
        try {
            $this->assertSame(0, $this->stubbed(Success(), 0.2)->begin_claim('n-' . $this->tag . '-in')['Status']);
            $this->assertSame('', (string) file_get_contents($log), 'within the floor: nothing logged');
            $this->assertSame(0, $this->stubbed(Success(), 0.0)->begin_claim('n-' . $this->tag . '-over')['Status']);
            $line = (string) file_get_contents($log);
            $this->assertStringContainsString('ApiDataIdp::begin_claim', $line);
            $this->assertStringContainsString('floor', $line);
            $this->assertStringNotContainsString('n-' . $this->tag, $line, 'the nonce is never logged');
        } finally {
            ini_set('error_log', $was === false ? '' : $was);
            @unlink($log);
        }
    }
}

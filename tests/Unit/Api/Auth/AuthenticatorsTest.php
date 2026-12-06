<?php

declare(strict_types=1);

use Ork\Api\Auth\BearerAuthenticator;
use Ork\Api\Auth\KeyAuthenticator;
use Ork\Api\Auth\OriginMatcher;
use Ork\Api\Auth\Principal;
use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Middleware\BearerAuth;
use Ork\Api\Kernel\Middleware\Cors;
use Ork\Api\Kernel\Middleware\KeyAuth;
use Ork\Api\Kernel\Middleware\ScopeCheck;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use PHPUnit\Framework\TestCase;

/** DB-free: every domain collaborator is a fake closure. */
final class AuthenticatorsTest extends TestCase
{
    private const TOKEN = 'abcdef0123456789abcdef0123456789';
    private const SK = 'ork_sk_live_abcdefghijkl_0123456789abcdef0123456789abcdef';

    /** @var list<array> */
    private array $audit = [];
    /** @var list<int> */
    private array $touched = [];
    /** @var list<string> */
    private array $ended = [];

    private function key(array $o = []): array
    {
        return $o + [
            'api_key_id' => 7, 'key_prefix' => 'abcdefghijkl', 'key_type' => 'secret', 'state' => 'active',
            'owner_mundane_id' => 55, 'scopes' => ['players:read', 'admin:read', 'admin:write'], 'acts_as_owner' => false,
            'allowed_origins' => [], 'allowed_ips' => [],
        ];
    }

    /** A well-formed acting key (secret, an allow-list that covers req()'s address, an expiry). */
    private function acting(array $o = []): array
    {
        return $this->key($o + ['acts_as_owner' => true, 'allowed_ips' => ['203.0.113.0/24'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 30 * 86400)]);
    }

    private function keyAuth(?array $key, array $o = []): KeyAuthenticator
    {
        return new KeyAuthenticator(
            $o['pepper'] ?? static fn () => true,
            static fn () => $key,
            function (int $id): void {
                $this->touched[] = $id;
            },
            $o['state'] ?? static fn () => ['restricted_now' => false],
            $o['admin'] ?? static fn () => true,
            function (string $e, array $f): void {
                $this->audit[] = [$e, $f];
            }
        );
    }

    private function bearerAuth(array $o = []): BearerAuthenticator
    {
        return new BearerAuthenticator(
            $o['authorize'] ?? static fn () => 99,
            $o['state'] ?? static fn () => ['restricted_now' => false, 'active' => false],
            $o['meta'] ?? static fn () => ['created' => gmdate('Y-m-d H:i:s')],
            $o['begin'] ?? static fn () => 'f00dfeedf00dfeedf00dfeedf00dfeed',
            function (string $t): void {
                $this->ended[] = $t;
            },
            $o['days'] ?? static fn () => 180,
            $o['now'] ?? null
        );
    }

    private function req(array $h = [], string $ip = '203.0.113.9'): Request
    {
        return new Request('GET', '/v2/x', [], $h, '', [], $ip, '01HZZZZZZZZZZZZZZZZZZZZZZZ');
    }

    private function problem(callable $fn): Problem
    {
        try {
            $fn();
        } catch (Problem $p) {
            return $p;
        }
        $this->fail('expected a Problem');
    }

    public function testNoKeyIsAnonymous(): void
    {
        $p = $this->keyAuth(null)->authenticate($this->req());
        $this->assertFalse($p->hasKey());
        $this->assertTrue($p->hasScope('public'));
        $this->assertFalse($p->hasScope('players:read'));
    }

    public function testPepperFailsClosed(): void
    {
        $e = $this->problem(fn () => $this->keyAuth($this->key(), ['pepper' => static fn () => false])->authenticate($this->req(['x-ork-key' => self::SK])));
        $this->assertSame([503, 'unavailable'], [$e->status, $e->errorCode]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function testKeyStates(string $state, int $status, string $code, bool $challenge): void
    {
        $e = $this->problem(fn () => $this->keyAuth($this->key(['state' => $state]))->authenticate($this->req(['x-ork-key' => self::SK])));
        $this->assertSame([$status, $code], [$e->status, $e->errorCode]);
        $this->assertSame($challenge ? 'X-Ork-Key' : null, $e->headers['WWW-Authenticate'] ?? null);
        $this->assertSame([], $this->touched);
    }

    public static function states(): array
    {
        return [
            'revoked' => ['revoked', 401, 'key_revoked', true],
            'expired' => ['expired', 401, 'key_expired', true],
            'suspended' => ['suspended', 403, 'key_suspended', false],
            'pending' => ['pending', 401, 'invalid_key', true],
        ];
    }

    public function testUnknownKeyIsInvalid(): void
    {
        $e = $this->problem(fn () => $this->keyAuth(null)->authenticate($this->req(['x-ork-key' => 'nope'])));
        $this->assertSame('invalid_key', $e->errorCode);
        $this->assertSame('X-Ork-Key', $e->headers['WWW-Authenticate']);
    }

    public function testActiveKeyTouchedAndScopes(): void
    {
        $p = $this->keyAuth($this->key())->authenticate($this->req(['x-ork-key' => self::SK]));
        $this->assertSame([7], $this->touched);
        $this->assertSame(7, $p->keyId());
        $this->assertSame(['players:read', 'admin:read', 'admin:write'], $p->scopes);
    }

    /**
     * Phase 3 gate F-4: a respondent route (`x-ork-audit: respondent`) never touches the key's last_used_at or client label,
     * which would date a player's answering to the minute; every other route still does.
     */
    public function testRespondentRoutesDoNotTouchTheKey(): void
    {
        $req = $this->req(['x-ork-key' => self::SK, 'x-ork-client' => 'app']);
        $req->route = ['id' => 'createSurveyResponse', 'audit' => 'respondent'];
        $p = $this->keyAuth($this->key())->authenticate($req);
        $this->assertTrue($p->hasKey());
        $this->assertSame([], $this->touched);
        $other = $this->req(['x-ork-key' => self::SK]);
        $other->route = ['id' => 'getSurvey'];
        $this->keyAuth($this->key())->authenticate($other);
        $this->assertSame([7], $this->touched);
    }

    public function testAdminScopesDroppedWhenOwnerNotAdmin(): void
    {
        $p = $this->keyAuth($this->key(), ['admin' => static fn () => false])->authenticate($this->req(['x-ork-key' => self::SK]));
        $this->assertSame(['players:read'], $p->scopes);
    }

    /** Phase 3 gate F-1: idp:integration is held like admin:* at request time, not only when the key is written. */
    public function testIdpIntegrationDroppedWhenOwnerNotAdmin(): void
    {
        $k = $this->key(['scopes' => ['players:read', 'idp:integration'], 'allowed_ips' => ['203.0.113.0/24']]);
        $p = $this->keyAuth($k, ['admin' => static fn () => false])->authenticate($this->req(['x-ork-key' => self::SK]));
        $this->assertSame(['players:read'], $p->scopes);
        $p = $this->keyAuth($k)->authenticate($this->req(['x-ork-key' => self::SK]));
        $this->assertSame(['players:read', 'idp:integration'], $p->scopes);
        $this->assertTrue(PrincipalFactory::hasAdminScope(['scopes' => ['idp:integration']]));
        $this->assertSame([], PrincipalFactory::effectiveScopes(['scopes' => ['idp:integration']], false));
    }

    public function testOwnerRestrictedOrMissingRefusedForActingAndAdminKeys(): void
    {
        $cases = [
            'acting' => $this->acting(['scopes' => ['players:read']]),
            'admin scope' => $this->key(['scopes' => ['admin:read']]),
            'idp scope' => $this->key(['scopes' => ['idp:integration'], 'allowed_ips' => ['203.0.113.0/24']]),
        ];
        foreach ($cases as $name => $k) {
            foreach ([['restricted_now' => true], null] as $state) {
                $e = $this->problem(fn () => $this->keyAuth($k, ['state' => static fn () => $state])->authenticate($this->req(['x-ork-key' => self::SK])));
                $this->assertSame([403, 'account_restricted'], [$e->status, $e->errorCode], $name);
            }
        }
        $this->assertSame([], $this->touched);
    }

    public function testOtherKeysNeverReadOwnerState(): void
    {
        $boom = static function (): never {
            throw new LogicException('account_state must not be read');
        };
        foreach (['publishable', 'secret'] as $type) {
            $k = $this->key(['key_type' => $type, 'scopes' => ['players:read']]);
            $p = $this->keyAuth($k, ['state' => $boom, 'admin' => $boom])->authenticate($this->req(['x-ork-key' => 'k']));
            $this->assertTrue($p->hasKey(), $type);
        }
    }

    public function testActingKeyNeverCarriesAdminWrite(): void
    {
        $p = $this->keyAuth($this->acting())->authenticate($this->req(['x-ork-key' => self::SK]));
        $this->assertSame(['players:read', 'admin:read'], $p->scopes);
    }

    public function testPublishableNeverCarriesForbiddenScopes(): void
    {
        $k = $this->key(['key_type' => 'publishable', 'scopes' => ['players:read', 'admin:read', 'idp:integration', 'bogus']]);
        $p = $this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'pk']));
        $this->assertSame(['players:read'], $p->scopes);
    }

    public function testSecretKeyFromBrowserRefusedAndFlagged(): void
    {
        $e = $this->problem(fn () => $this->keyAuth($this->key())->authenticate($this->req(['x-ork-key' => self::SK, 'origin' => 'https://a.example'])));
        $this->assertSame([403, 'origin_not_allowed'], [$e->status, $e->errorCode]);
        $this->assertSame('key.secret_in_browser', $this->audit[0][0]);
        $this->assertSame(7, $this->audit[0][1]['api_key_id']);
        $this->assertSame([], $this->touched);
    }

    public function testPublishableOrigins(): void
    {
        $k = $this->key(['key_type' => 'publishable', 'allowed_origins' => ['https://ok.example/']]);
        $p = $this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'pk', 'origin' => 'HTTPS://OK.example']));
        $this->assertTrue($p->hasKey());
        // no Origin (non-browser client) is not refused
        $this->assertTrue($this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'pk']))->hasKey());
        $e = $this->problem(fn () => $this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'pk', 'origin' => 'https://evil.example'])));
        $this->assertSame([403, 'origin_not_allowed'], [$e->status, $e->errorCode]);
        $this->assertSame('origin.denied', $this->audit[0][0]);
        // empty allow-list means any origin
        $any = $this->key(['key_type' => 'publishable']);
        $this->assertTrue($this->keyAuth($any)->authenticate($this->req(['x-ork-key' => 'pk', 'origin' => 'https://evil.example']))->hasKey());
    }

    public function testIpAllowList(): void
    {
        $k = $this->key(['allowed_ips' => ['198.51.100.0/24', '2001:db8::/32']]);
        $this->assertTrue($this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'k'], '198.51.100.77'))->hasKey());
        $this->assertTrue($this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'k'], '2001:db8::1'))->hasKey());
        $e = $this->problem(fn () => $this->keyAuth($k)->authenticate($this->req(['x-ork-key' => 'k'], '203.0.113.9')));
        $this->assertSame([403, 'ip_not_allowed'], [$e->status, $e->errorCode]);
    }

    /** G-09: the acting-key invariants are re-checked on every request, not only when the key is written. */
    public function testActingKeyInvariantsAreEnforcedAtRequestTime(): void
    {
        $this->assertTrue($this->keyAuth($this->acting())->authenticate($this->req(['x-ork-key' => self::SK]))->hasKey());
        $this->touched = [];
        $boom = static function (): never {
            throw new LogicException('owner state must not be read for a malformed acting key');
        };
        $cases = [
            'publishable' => [$this->acting(['key_type' => 'publishable']), 'not_secret'],
            'empty allow-list' => [$this->acting(['allowed_ips' => []]), 'no_allowed_ips'],
            'undecodable allow-list' => [$this->acting(['allowed_ips' => '{not json']), 'no_allowed_ips'],
            'no expiry' => [$this->acting(['expires_at' => null]), 'no_expiry'],
            'empty expiry' => [$this->acting(['expires_at' => '']), 'no_expiry'],
            'zero-date expiry' => [$this->acting(['expires_at' => '0000-00-00 00:00:00']), 'no_expiry'],
            'unparseable expiry' => [$this->acting(['expires_at' => 'soon']), 'no_expiry'],
            // M-5: to_record's sentinel for an allow-list that did not decode
            'corrupt allow-list sentinel' => [$this->acting(['allowed_ips' => ['deny-all']]), 'no_allowed_ips'],
            'sentinel beside a range' => [$this->acting(['allowed_ips' => ['203.0.113.0/24', 'deny-all']]), 'no_allowed_ips'],
            // M-5: overview 5.2, an acting key expires no more than 365 days out
            'expiry beyond 365 days' => [$this->acting(['expires_at' => gmdate('Y-m-d H:i:s', time() + 366 * 86400)]), 'expiry_too_far'],
        ];
        $missing = $this->acting();
        unset($missing['expires_at']);
        $cases['expiry absent'] = [$missing, 'no_expiry'];
        foreach ($cases as $label => [$k, $reason]) {
            $this->audit = [];
            $e = $this->problem(fn () => $this->keyAuth($k, ['state' => $boom, 'admin' => $boom])->authenticate($this->req(['x-ork-key' => self::SK])));
            $this->assertSame([401, 'invalid_key'], [$e->status, $e->errorCode], $label);
            $this->assertSame('X-Ork-Key', $e->headers['WWW-Authenticate'] ?? null, $label);
            $this->assertCount(1, $this->audit, $label);
            [$event, $fields] = $this->audit[0];
            $this->assertSame('key.acting_invalid', $event, $label);
            $this->assertSame(401, $fields['status'], $label);
            $this->assertSame(7, $fields['api_key_id'], $label);
            $this->assertContains($reason, $fields['detail']['reasons'], $label);
        }
        $this->assertSame([], $this->touched, 'a refused key is never touched');
        // 365 days out is still within the limit.
        $edge = $this->acting(['expires_at' => gmdate('Y-m-d H:i:s', time() + 365 * 86400 - 60)]);
        $this->assertTrue($this->keyAuth($edge)->authenticate($this->req(['x-ork-key' => self::SK]))->hasKey());
    }

    public function testUndecodableAllowListIsDenyAll(): void
    {
        foreach (['{not json', '"203.0.113.9"', '42'] as $raw) {
            $e = $this->problem(fn () => $this->keyAuth($this->key(['allowed_ips' => $raw]))->authenticate($this->req(['x-ork-key' => 'k'])));
            $this->assertSame([403, 'ip_not_allowed'], [$e->status, $e->errorCode], $raw);
        }
        // A stored JSON list still works.
        $this->assertTrue($this->keyAuth($this->key(['allowed_ips' => '["203.0.113.0/24"]']))->authenticate($this->req(['x-ork-key' => 'k']))->hasKey());
        $this->assertTrue($this->keyAuth($this->key(['allowed_ips' => '[]']))->authenticate($this->req(['x-ork-key' => 'k']))->hasKey());
    }

    public function testCidrEdges(): void
    {
        $this->assertTrue(KeyAuthenticator::ipInCidr('10.0.0.5', '10.0.0.5'));
        $this->assertFalse(KeyAuthenticator::ipInCidr('10.0.0.6', '10.0.0.5'));
        $this->assertTrue(KeyAuthenticator::ipInCidr('10.1.2.3', '10.0.0.0/7'));
        $this->assertFalse(KeyAuthenticator::ipInCidr('12.0.0.1', '10.0.0.0/7'));
        $this->assertTrue(KeyAuthenticator::ipInCidr('::ffff:10.0.0.9', '10.0.0.0/24'));
        $this->assertFalse(KeyAuthenticator::ipInCidr('10.0.0.9', '10.0.0.0/33'));
        $this->assertFalse(KeyAuthenticator::ipInCidr('10.0.0.9', 'garbage'));
        $this->assertFalse(KeyAuthenticator::ipInCidr('10.0.0.9', '2001:db8::/32'));
    }

    // ---- Bearer ------------------------------------------------------------------

    private function keyOnly(array $o = []): Principal
    {
        return PrincipalFactory::forKey($this->key($o), true);
    }

    public function testBearerWithoutKeyIsKeyRequired(): void
    {
        $e = $this->problem(fn () => $this->bearerAuth()->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), PrincipalFactory::anonymous()));
        $this->assertSame([401, 'key_required'], [$e->status, $e->errorCode]);
        $this->assertSame('X-Ork-Key', $e->headers['WWW-Authenticate']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badHeaders')]
    public function testMalformedBearer(string $h): void
    {
        $e = $this->problem(fn () => $this->bearerAuth()->authenticate($this->req(['authorization' => $h]), $this->keyOnly()));
        $this->assertSame([401, 'invalid_token'], [$e->status, $e->errorCode]);
        $this->assertSame('Bearer', $e->headers['WWW-Authenticate']);
    }

    public static function badHeaders(): array
    {
        return [['Bearer short'], ['Bearer ' . self::TOKEN . 'x'], ['Basic abc'], ['Bearer ' . strtoupper(self::TOKEN)], ['Bearer']];
    }

    public function testUnknownTokenInvalid(): void
    {
        $e = $this->problem(fn () => $this->bearerAuth(['authorize' => static fn () => 0])->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $this->keyOnly()));
        $this->assertSame('invalid_token', $e->errorCode);
    }

    public function testRestrictedAccountRefusedInactiveAccepted(): void
    {
        $e = $this->problem(fn () => $this->bearerAuth(['state' => static fn () => ['restricted_now' => true]])->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $this->keyOnly()));
        $this->assertSame([403, 'account_restricted'], [$e->status, $e->errorCode]);
        $p = $this->bearerAuth()->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $this->keyOnly());
        $this->assertSame([99, 'session', self::TOKEN], [$p->actorId, $p->actorVia, $p->sessionToken]);
    }

    public function testSessionAge(): void
    {
        $old = ['meta' => static fn () => ['created' => gmdate('Y-m-d H:i:s', time() - 181 * 86400)]];
        $e = $this->problem(fn () => $this->bearerAuth($old)->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $this->keyOnly()));
        $this->assertSame([401, 'token_expired'], [$e->status, $e->errorCode]);
        $this->assertSame('Bearer', $e->headers['WWW-Authenticate']);
        // 0 = off
        $p = $this->bearerAuth($old + ['days' => static fn () => 0])->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $this->keyOnly());
        $this->assertSame(99, $p->actorId);
    }

    public function testActingKeyUsesActorSessionAndRefusesBearer(): void
    {
        $acting = $this->keyOnly(['acts_as_owner' => true]);
        $p = $this->bearerAuth()->authenticate($this->req(), $acting);
        $this->assertSame([55, 'service_key', 'f00dfeedf00dfeedf00dfeedf00dfeed'], [$p->actorId, $p->actorVia, $p->sessionToken]);
        $e = $this->problem(fn () => $this->bearerAuth()->authenticate($this->req(['authorization' => 'Bearer ' . self::TOKEN]), $acting));
        $this->assertSame([400, 'bad_request'], [$e->status, $e->errorCode]);
        $e = $this->problem(fn () => $this->bearerAuth(['begin' => static fn () => ''])->authenticate($this->req(), $acting));
        $this->assertSame(503, $e->status);
    }

    public function testKeyOnlyRowsOfTheMatrix(): void
    {
        $pub = PrincipalFactory::forKey($this->key(['key_type' => 'publishable']), false);
        $this->assertFalse($pub->hasActor());
        $sec = $this->bearerAuth()->authenticate($this->req(), $this->keyOnly());
        $this->assertSame(['none', 0], [$sec->actorVia, $sec->actorId]);
    }

    // ---- middleware --------------------------------------------------------------

    public function testMiddlewareChainSetsAndReplacesPrincipalAndEndsActorOnThrow(): void
    {
        $k = $this->acting();
        $req = $this->req(['x-ork-key' => self::SK]);
        $seen = null;
        $resp = (new KeyAuth($this->keyAuth($k)))->handle($req, function (Request $r) use (&$seen) {
            return (new BearerAuth($this->bearerAuth()))->handle($r, function (Request $r2) use (&$seen) {
                $seen = $r2->principal;
                return new Response(200);
            });
        });
        $this->assertSame(200, $resp->status);
        $this->assertSame('service_key', $seen->actorVia);
        $this->assertSame([], $this->ended, 'a normal completion is left to EndActorSession and the shutdown hook');

        try {
            (new BearerAuth($this->bearerAuth()))->handle($this->withPrincipal($req, $this->keyOnly(['acts_as_owner' => true])), static function () {
                throw new RuntimeException('boom');
            });
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertSame(['f00dfeedf00dfeedf00dfeedf00dfeed'], $this->ended);
        }
    }

    private function withPrincipal(Request $r, Principal $p): Request
    {
        $r->principal = $p;
        return $r;
    }

    public function testScopeCheck(): void
    {
        $mw = new ScopeCheck();
        $ok = static fn () => new Response(200);
        $req = function (?string $scope, ?Principal $p): Request {
            $r = $this->req();
            $r->route = $scope === null ? null : ['scope' => $scope];
            $r->principal = $p;
            return $r;
        };
        $this->assertSame(200, $mw->handle($req('public', PrincipalFactory::anonymous()), $ok)->status);
        // G-16: only an explicit 'public' is public; a route without a scope fails closed (LogicException -> 500).
        foreach ([null, ''] as $missing) {
            try {
                $mw->handle($req($missing, PrincipalFactory::anonymous()), $ok);
                $this->fail('a missing scope must not pass');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $r = $this->req();
        $r->route = ['scope' => ['players:read']];
        $r->principal = $this->keyOnly();
        try {
            $mw->handle($r, $ok);
            $this->fail('a non-string scope must not pass');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(200, $mw->handle($req('players:read', $this->keyOnly()), $ok)->status);
        $e = $this->problem(fn () => $mw->handle($req('players:write', $this->keyOnly()), $ok));
        $this->assertSame([403, 'insufficient_scope'], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('players:write', (string) $e->detail);
        $e = $this->problem(fn () => $mw->handle($req('players:read', PrincipalFactory::anonymous()), $ok));
        $this->assertSame([401, 'key_required'], [$e->status, $e->errorCode]);
        // admin:read dropped because the owner is no longer an admin
        $dropped = PrincipalFactory::forKey($this->key(), false);
        $e = $this->problem(fn () => $mw->handle($req('admin:read', $dropped), $ok));
        $this->assertSame('insufficient_scope', $e->errorCode);
    }

    // ---- shared origin matcher / Cors --------------------------------------------

    public function testCorsAndKeyAuthShareTheMatcher(): void
    {
        $key = $this->key(['key_type' => 'publishable', 'allowed_origins' => ['https://ok.example/']]);
        foreach (['https://ok.example', 'https://OK.example', 'https://evil.example', ''] as $origin) {
            $matcher = OriginMatcher::matches($origin, OriginMatcher::allowList($key));
            $h = ['x-ork-key' => 'pk'] + ($origin === '' ? [] : ['origin' => $origin]);
            $r = $this->req($h);
            $r->principal = PrincipalFactory::forKey($key, false);
            $resp = (new Cors())->handle($r, static fn () => new Response(200));
            $this->assertSame($matcher, isset($resp->headers['Access-Control-Allow-Origin']), $origin);
            $this->assertSame('Origin', $resp->headers['Vary'] ?? null, 'Vary whenever the allow-list was consulted');
        }
    }

    public function testCorsStripsPreSetAcaoWhenNoneDecided(): void
    {
        $r = $this->req(['origin' => 'https://a.example']);
        $r->principal = PrincipalFactory::forKey($this->key(), false); // secret key
        $resp = (new Cors())->handle($r, static fn () => new Response(200, ['access-control-allow-origin' => '*']));
        $this->assertSame([], array_filter(array_keys($resp->headers), static fn ($h) => strcasecmp($h, 'access-control-allow-origin') === 0));
    }
}

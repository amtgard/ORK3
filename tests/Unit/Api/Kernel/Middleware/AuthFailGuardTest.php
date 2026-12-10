<?php

declare(strict_types=1);

use Ork\Api\Kernel\Middleware\AuthFailGuard;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\RateLimit\Limits;
use PHPUnit\Framework\TestCase;

/** F-30 G-18: the failed-authentication bucket counts credential failures only. DB-free. */
final class AuthFailGuardTest extends TestCase
{
    private int $now = 1_800_000_000;

    private function guard(): AuthFailGuard
    {
        $clock = fn (): int => $this->now;
        return new AuthFailGuard(new Limiter(new ArrayStore($clock), null, $clock));
    }

    private function req(string $ip = '198.51.100.7'): Request
    {
        return new Request('GET', '/v2/x', [], ['x-ork-key' => 'ork_sk_live_x'], '', [], $ip, '01ARZ3NDEKTSV4RRFFQ69G5FAV');
    }

    /** Runs the guard over an inner layer that throws $p, swallowing it. */
    private function failWith(AuthFailGuard $g, Problem $p, ?Request $r = null): void
    {
        try {
            $g->handle($r ?? $this->req(), static fn () => throw $p);
        } catch (Problem $e) {
            $this->assertSame($p, $e, 'the inner problem is rethrown unchanged');
        }
    }

    private function isLimited(AuthFailGuard $g, ?Request $r = null): bool
    {
        try {
            $g->handle($r ?? $this->req(), static fn () => new Response(200));
            return false;
        } catch (Problem $e) {
            $this->assertSame(429, $e->status);
            return true;
        }
    }

    public static function credentialCodes(): array
    {
        return array_map(static fn ($c) => [$c], [
            'invalid_key' => 'invalid_key', 'key_required' => 'key_required', 'key_revoked' => 'key_revoked',
            'key_expired' => 'key_expired', 'invalid_token' => 'invalid_token', 'token_expired' => 'token_expired',
            'invalid_credentials' => 'invalid_credentials',
            // M-1: only a known non-credential code is exempt; an empty or unknown code counts.
            'empty' => '', 'unknown' => 'something_new',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('credentialCodes')]
    public function testCredentialFailuresFillTheBucket(string $code): void
    {
        $g = $this->guard();
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $this->assertFalse($this->isLimited($g), "after $i failures");
            $this->failWith($g, new Problem(401, $code, 't'));
        }
        $this->assertTrue($this->isLimited($g));
    }

    public function testActorRequiredNeverCounts(): void
    {
        $g = $this->guard();
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE * 2; $i++) {
            $this->failWith($g, new Problem(401, 'actor_required', 't'));
        }
        $this->assertFalse($this->isLimited($g), 'a keyed client calling actor routes without a token is not guessing');
    }

    public function testRenderedResponsesCountByTheirProblemCode(): void
    {
        $g = $this->guard();
        $problem = static fn (string $code) => static fn () => new Response(401, ['Content-Type' => 'application/problem+json'], json_encode(['status' => 401, 'code' => $code]));
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE * 2; $i++) {
            $g->handle($this->req(), $problem('actor_required'));
        }
        $this->assertFalse($this->isLimited($g));
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $g->handle($this->req(), $problem('invalid_token'));
        }
        $this->assertTrue($this->isLimited($g));
        // A bare 401 that carries no code, or an unreadable body, is counted.
        $junk = $this->req('198.51.100.9');
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $g->handle($junk, static fn () => new Response(401, [], '{not json'));
        }
        $this->assertTrue($this->isLimited($g, $junk));
        $other = $this->req('198.51.100.8');
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $g->handle($other, static fn () => new Response(401));
        }
        $this->assertTrue($this->isLimited($g, $other));
    }

    public function testOtherStatusesNeverCount(): void
    {
        $g = $this->guard();
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE * 2; $i++) {
            $this->failWith($g, new Problem(403, 'key_suspended', 't'));
            $this->failWith($g, new Problem(404, 'not_found', 't'));
        }
        $this->assertFalse($this->isLimited($g));
    }
}

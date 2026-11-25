<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'model/model.KeyPageSecurity.php';

/** Session stand-in with the ORK Session's magic accessors. */
final class KpsFakeSession
{
    private array $v = [];

    public function __get($n)
    {
        return $this->v[$n] ?? null;
    }

    public function __set($n, $val)
    {
        $this->v[$n] = $val;
    }

    public function __isset($n)
    {
        return isset($this->v[$n]);
    }
}

/** Memcached stand-in whose counters can be read back (the bootstrap stub cannot). */
final class KpsFakeStore
{
    public array $c = [];
    public bool $up = true;

    public function getStats(): array
    {
        return $this->up ? ['x:1' => ['pid' => 1]] : ['x:1' => ['pid' => -1]];
    }

    public function increment(string $k, int $by = 1)
    {
        return array_key_exists($k, $this->c) ? ($this->c[$k] += $by) : false;
    }

    public function add(string $k, $v, int $ttl = 0): bool
    {
        if (array_key_exists($k, $this->c)) {
            return false;
        }
        $this->c[$k] = $v;
        return true;
    }

    public function delete(string $k): bool
    {
        unset($this->c[$k]);
        return true;
    }
}

final class KeyPageSecurityTest extends TestCase
{
    private int $calls = 0;
    private int $now = 1000000;

    private function make(?KpsFakeSession $s = null, ?KpsFakeStore $store = null): Model_KeyPageSecurity
    {
        if ($s === null) {
            $s = new KpsFakeSession();
            $s->user_id = 7;
        }
        return new Model_KeyPageSecurity(
            $s,
            $store ?? new KpsFakeStore(),
            function (int $pid, string $pw): bool {
                $this->calls++;
                return $pw === 'right';
            },
            fn () => $this->now
        );
    }

    public function testCsrfMintsOncePerSessionAndNeverOnValidate(): void
    {
        $s = new KpsFakeSession();
        $m = $this->make($s);
        $this->assertFalse($m->csrf_valid('x'), 'validating mints nothing');
        $this->assertNull($s->key_page_csrf);
        $t = $m->csrf_token();
        $this->assertSame(64, strlen($t));
        $this->assertSame($t, $m->csrf_token());
        $this->assertTrue($m->csrf_valid($t));
        $this->assertFalse($m->csrf_valid(substr($t, 1) . 'a'));
        $this->assertFalse($m->csrf_valid(null));
        $this->assertNotSame($t, $this->make()->csrf_token(), 'another session, another token');
    }

    public function testSuccessRecordsTimeAndFreshnessExpires(): void
    {
        $m = $this->make();
        $this->assertFalse($m->step_up_fresh());
        $this->assertTrue($m->step_up(7, 'right'));
        $this->assertTrue($m->step_up_fresh());
        $this->now += 10 * 60;
        $this->assertTrue($m->step_up_fresh(), 'exactly ten minutes is still fresh');
        $this->now += 1;
        $this->assertFalse($m->step_up_fresh());
        $this->assertTrue($m->step_up_fresh(11));
    }

    public function testStepUpDoesNotCarryToAnotherPlayerOnTheSameSession(): void
    {
        $s = new KpsFakeSession();
        $s->user_id = 7;
        $m = $this->make($s);
        $this->assertTrue($m->step_up(7, 'right'));
        $this->assertTrue($m->step_up_fresh());
        $s->user_id = 8;   // logout leaves the PHP session; the next player logs in on it
        $this->assertFalse($m->step_up_fresh());
        $s->user_id = null;
        $this->assertFalse($m->step_up_fresh());
        $s->user_id = 7;
        $this->assertTrue($m->step_up_fresh());
    }

    public function testWrongPasswordIsNotFresh(): void
    {
        $m = $this->make();
        $this->assertFalse($m->step_up(7, 'wrong'));
        $this->assertFalse($m->step_up_fresh());
    }

    public function testSixthAttemptIsRefusedWithoutCheckingEvenWithTheRightPassword(): void
    {
        $m = $this->make();
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($m->step_up(7, 'wrong'));
        }
        $this->assertSame(5, $this->calls);
        $this->assertTrue($m->step_up_locked(7));
        $this->assertFalse($m->step_up(7, 'right'));
        $this->assertSame(5, $this->calls, 'the password was not checked');
        $this->assertFalse($m->step_up_fresh());
        $this->assertFalse($this->make(null, new KpsFakeStore())->step_up_locked(8), 'other players unaffected');
    }

    public function testCountSurvivesANewPhpSession(): void
    {
        $store = new KpsFakeStore();
        $a = $this->make(null, $store);
        for ($i = 0; $i < 5; $i++) {
            $a->step_up(7, 'wrong');
        }
        $b = $this->make(null, $store);
        $this->assertFalse($b->step_up(7, 'right'));
        $this->assertFalse($b->step_up_fresh());
    }

    public function testFailsClosedWhenMemcachedIsDown(): void
    {
        $store = new KpsFakeStore();
        $store->up = false;
        $m = $this->make(null, $store);
        $this->assertTrue($m->step_up_locked(7));
        $this->assertFalse($m->step_up(7, 'right'));
        $this->assertSame(0, $this->calls);
    }

    public function testSuccessClearsTheCount(): void
    {
        $store = new KpsFakeStore();
        $m = $this->make(null, $store);
        $m->step_up(7, 'wrong');
        $m->step_up(7, 'wrong');
        $this->assertTrue($m->step_up(7, 'right'));
        $this->assertSame([], $store->c);
    }
}

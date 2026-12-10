<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Subject;
use PHPUnit\Framework\TestCase;

final class PresenterTest extends TestCase
{
    private function p(array $props): Presenter
    {
        return new Presenter(['T' => [
            'type' => 'object', 'nullable' => false,
            'properties' => $props,
            'required' => array_keys($props),
        ]]);
    }

    private static function s(string $vis = 'public', array $extra = []): array
    {
        return $extra + ['type' => 'string', 'nullable' => false, 'visibility' => $vis];
    }

    private function player(): Presenter
    {
        return $this->p([
            'player_id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
            'persona' => self::s('public'),
            'phone' => self::s('self'),
            'notes' => self::s('officer'),
            'internal' => self::s('admin'),
            'given' => self::s('player.given_name'),
            'surname' => self::s('player.surname'),
            'other' => self::s('player.self_or_officer'),
            'email' => self::s('player.email'),
        ]);
    }

    private function row(): array
    {
        return [
            'player_id' => '12', 'persona' => 'Bob', 'phone' => '555', 'notes' => 'n', 'internal' => 'i',
            'given' => 'Robert', 'surname' => 'Smith', 'other' => 'Rob', 'email' => 'b@x.org',
            'password_salt' => 'SALT', 'token' => 'TOK', 'UserName' => 'bob',
        ];
    }

    public function testPiiCanaryNeverEmittedForAnyTier(): void
    {
        foreach ([['public'], ['public', 'authenticated'], ['public', 'authenticated', 'self', 'officer', 'admin']] as $tiers) {
            $json = json_encode($this->player()->present($this->row(), 'T', $tiers, ['show_given' => true, 'show_email' => true]));
            foreach (['password_salt', 'SALT', 'token', 'TOK', 'UserName'] as $needle) {
                $this->assertStringNotContainsString($needle, $json);
            }
        }
    }

    public function testSelfOfficerIndependent(): void
    {
        $base = ['public', 'authenticated'];
        $self = $this->player()->present($this->row(), 'T', [...$base, 'self']);
        $this->assertArrayHasKey('phone', $self);
        $this->assertArrayNotHasKey('notes', $self);
        $off = $this->player()->present($this->row(), 'T', [...$base, 'officer']);
        $this->assertArrayHasKey('notes', $off);
        $this->assertArrayNotHasKey('phone', $off);
        $both = $this->player()->present($this->row(), 'T', [...$base, 'self', 'officer']);
        $this->assertArrayHasKey('phone', $both);
        $this->assertArrayHasKey('notes', $both);
        $this->assertArrayNotHasKey('internal', $both);
    }

    public function testHiddenOmittedAndCast(): void
    {
        $out = $this->player()->present($this->row(), 'T', ['public']);
        $this->assertSame(['player_id' => 12, 'persona' => 'Bob'], $out);
    }

    public function testAnonymousNeverSeesRealNamesOrEmail(): void
    {
        $facts = ['show_given' => true, 'show_surname' => true, 'show_email' => true];
        $out = $this->player()->present($this->row(), 'T', ['public'], $facts);
        foreach (['given', 'surname', 'email', 'other'] as $k) {
            $this->assertArrayNotHasKey($k, $out);
        }
    }

    public function testAuthenticatedStrangerOptInCombinations(): void
    {
        $t = ['public', 'authenticated'];
        $none = $this->player()->present($this->row(), 'T', $t, []);
        $this->assertArrayNotHasKey('given', $none);
        $this->assertArrayNotHasKey('surname', $none);
        $this->assertArrayNotHasKey('email', $none);
        $g = $this->player()->present($this->row(), 'T', $t, ['show_given' => true]);
        $this->assertArrayHasKey('given', $g);
        $this->assertArrayNotHasKey('surname', $g);
        $sn = $this->player()->present($this->row(), 'T', $t, ['show_surname' => true]);
        $this->assertArrayHasKey('surname', $sn);
        $this->assertArrayNotHasKey('given', $sn);
        $both = $this->player()->present($this->row(), 'T', $t, ['show_given' => true, 'show_surname' => true, 'show_email' => true]);
        $this->assertArrayHasKey('given', $both);
        $this->assertArrayHasKey('surname', $both);
        $this->assertArrayHasKey('email', $both);
        $this->assertArrayNotHasKey('other', $both);
    }

    public function testRestrictedPlayerHidesNamesAndEmailFromStranger(): void
    {
        $f = ['show_given' => true, 'show_surname' => true, 'show_email' => true, 'restricted' => true];
        $out = $this->player()->present($this->row(), 'T', ['public', 'authenticated'], $f);
        foreach (['given', 'surname', 'email'] as $k) {
            $this->assertArrayNotHasKey($k, $out);
        }
        $self = $this->player()->present($this->row(), 'T', ['public', 'authenticated', 'self'], $f);
        $this->assertArrayHasKey('given', $self);
        $this->assertArrayHasKey('surname', $self);
    }

    public function testSelfOfficerAdminSeeNamesWithoutOptIn(): void
    {
        foreach (['self', 'officer', 'admin'] as $t) {
            $out = $this->player()->present($this->row(), 'T', ['public', 'authenticated', $t], []);
            $this->assertArrayHasKey('given', $out, $t);
            $this->assertArrayHasKey('surname', $out, $t);
            $this->assertArrayHasKey('email', $out, $t);
        }
    }

    public function testSelfOrOfficerRule(): void
    {
        foreach (['self', 'officer', 'admin'] as $t) {
            $this->assertArrayHasKey('other', $this->player()->present($this->row(), 'T', ['public', 'authenticated', $t]), $t);
        }
        $this->assertArrayNotHasKey('other', $this->player()->present($this->row(), 'T', ['public', 'authenticated']));
        $this->assertArrayNotHasKey('other', $this->player()->present($this->row(), 'T', ['public']));
    }

    public function testOldRealNameRuleIsGone(): void
    {
        $p = $this->p(['x' => self::s('player.real_name')]);
        $this->assertSame([], $p->present(['x' => 'a'], 'T', ['public', 'authenticated', 'self', 'admin']));
    }

    public function testMissingVisibilityIsContractBug(): void
    {
        $p = $this->p(['x' => ['type' => 'string', 'nullable' => false]]);
        $this->expectException(\LogicException::class);
        $p->present(['x' => 'a'], 'T', ['public', 'admin']);
    }

    public function testMissingVisibilityOmittedInProduction(): void
    {
        $this->inProduction(function (): void {
            $p = $this->p(['x' => ['type' => 'string', 'nullable' => false], 'y' => self::s()]);
            $this->assertSame(['y' => 'b'], $p->present(['x' => 'a', 'y' => 'b'], 'T', ['public', 'admin']));
        });
    }

    public function testObjectWithoutPropertiesAndArrayWithoutItems(): void
    {
        $o = $this->p(['o' => ['type' => 'object', 'nullable' => false, 'visibility' => 'public']]);
        try {
            $o->present(['o' => ['password_salt' => 'S']], 'T', ['public']);
            $this->fail('expected LogicException');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('without declared properties', $e->getMessage());
        }
        $a = $this->p(['a' => ['type' => 'array', 'nullable' => false, 'visibility' => 'public']]);
        try {
            $a->present(['a' => []], 'T', ['public']);
            $this->fail('expected LogicException');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('without declared items', $e->getMessage());
        }
        $this->inProduction(function () use ($o, $a): void {
            $this->assertSame([], $o->present(['o' => ['password_salt' => 'S']], 'T', ['public']));
            $this->assertSame([], $a->present(['a' => [['password_salt' => 'S']]], 'T', ['public']));
        });
    }

    public function testEmptyAndZeroDatesArePresentedAsNull(): void
    {
        $p = $this->p([
            'at' => self::s('public', ['format' => 'date-time', 'nullable' => true]),
            'd' => self::s('public', ['format' => 'date', 'nullable' => true]),
        ]);
        foreach (['', '0000-00-00 00:00:00', '0000-00-00', null] as $z) {
            $this->assertSame(['at' => null, 'd' => null], $p->present(['at' => $z, 'd' => $z], 'T', ['public']), var_export($z, true));
        }
    }

    private function inProduction(callable $fn): void
    {
        $prev = getenv('ENVIRONMENT');
        putenv('ENVIRONMENT=PROD');
        $log = ini_set('error_log', '/dev/null');
        try {
            $fn();
        } finally {
            putenv($prev === false ? 'ENVIRONMENT' : 'ENVIRONMENT=' . $prev);
            ini_set('error_log', (string) $log);
        }
    }

    public function testZeroDateOnNonNullablePropertyIsContractBug(): void
    {
        foreach (['0000-00-00', ''] as $z) {
            try {
                $this->p(['d' => self::s('public', ['format' => 'date'])])->present(['d' => $z], 'T', ['public']);
                $this->fail('a zero date on a non-nullable property must throw in TEST: ' . var_export($z, true));
            } catch (\LogicException $e) {
                $this->assertStringContainsString('not nullable', $e->getMessage());
            }
        }
        $this->expectException(\LogicException::class);
        $this->p(['at' => self::s('public', ['format' => 'date-time'])])->present(['at' => '0000-00-00 00:00:00'], 'T', ['public']);
    }

    public function testNullOnNonNullablePropertyIsNullInProduction(): void
    {
        $this->inProduction(function (): void {
            $p = $this->p(['d' => self::s('public', ['format' => 'date']), 'x' => self::s()]);
            $this->assertSame(['d' => null, 'x' => null], $p->present(['d' => '0000-00-00', 'x' => null], 'T', ['public']));
        });
    }

    public function testNullInputOnNonNullablePropertyThrowsInTest(): void
    {
        $this->expectException(\LogicException::class);
        $this->p(['x' => self::s()])->present(['x' => null], 'T', ['public']);
    }

    public function testUnknownRuleFailsClosed(): void
    {
        $p = $this->p(['x' => self::s('nope.rule')]);
        $this->assertSame([], $p->present(['x' => 'a'], 'T', ['public', 'admin']));
    }

    public function testNullableMissingIsNull(): void
    {
        $p = $this->p(['a' => self::s('public', ['nullable' => true])]);
        $this->assertSame(['a' => null], $p->present([], 'T', ['public']));
    }

    public function testMissingNonNullableThrowsInTest(): void
    {
        $this->expectException(\LogicException::class);
        $this->p(['a' => self::s()])->present([], 'T', ['public']);
    }

    public function testMissingNonNullableOmittedInProduction(): void
    {
        putenv('ENVIRONMENT=PROD');
        $prev = ini_set('error_log', '/dev/null');
        try {
            $out = $this->p(['a' => self::s(), 'b' => self::s()])->present(['b' => 'x'], 'T', ['public']);
            $this->assertSame(['b' => 'x'], $out);
        } finally {
            putenv('ENVIRONMENT=TEST');
            ini_set('error_log', (string) $prev);
        }
    }

    public function testStringKeepsLeadingZeros(): void
    {
        $out = $this->p(['code' => self::s()])->present(['code' => '00123'], 'T', ['public']);
        $this->assertSame('00123', $out['code']);
    }

    public function testDateFormats(): void
    {
        $tz = date_default_timezone_get();
        date_default_timezone_set('America/Chicago');
        try {
            $p = $this->p([
                'at' => self::s('public', ['format' => 'date-time']),
                'local' => self::s('public', ['format' => 'local-date-time']),
                'd' => self::s('public', ['format' => 'date']),
                't' => self::s('public', ['format' => 'time']),
            ]);
            $out = $p->present(['at' => '2026-01-15 12:00:00', 'local' => '2026-01-15 12:00:00', 'd' => '2026-01-15', 't' => '12:00:00'], 'T', ['public']);
            $this->assertSame('2026-01-15T18:00:00Z', $out['at']);
            $this->assertSame('2026-01-15 12:00:00', $out['local']);
            $this->assertSame('2026-01-15', $out['d']);
            $this->assertSame('12:00:00', $out['t']);
        } finally {
            date_default_timezone_set($tz);
        }
    }

    public function testNestedObjectsAndArrays(): void
    {
        $item = ['type' => 'object', 'nullable' => false, 'properties' => [
            'id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
            'secret' => self::s('admin'),
        ]];
        $p = $this->p([
            'items' => ['type' => 'array', 'nullable' => false, 'visibility' => 'public', 'items' => $item],
            'child' => $item + ['visibility' => 'public'],
        ]);
        $out = $p->present([
            'items' => [['id' => '1', 'secret' => 's', 'x' => 1], ['id' => 2, 'secret' => 's']],
            'child' => ['id' => '3', 'secret' => 's'],
        ], 'T', ['public']);
        $this->assertSame(['items' => [['id' => 1], ['id' => 2]], 'child' => ['id' => 3]], $out);
    }

    public function testSubjectUnchanged(): void
    {
        $this->assertSame('player', Subject::player(3)->kind);
    }
}

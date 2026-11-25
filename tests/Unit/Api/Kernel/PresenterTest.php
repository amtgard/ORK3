<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Subject;
use PHPUnit\Framework\TestCase;

final class PresenterTest extends TestCase
{
    private function p(array $props, array $required = null): Presenter
    {
        return new Presenter(['T' => [
            'type' => 'object', 'nullable' => false,
            'properties' => $props,
            'required' => $required ?? array_keys($props),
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
            'given' => self::s('player.real_name'),
            'email' => self::s('player.email'),
        ]);
    }

    private function row(): array
    {
        return [
            'player_id' => '12', 'persona' => 'Bob', 'phone' => '555', 'notes' => 'n', 'internal' => 'i',
            'given' => 'Robert', 'email' => 'b@x.org',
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

    public function testNamedRules(): void
    {
        $anon = $this->player()->present($this->row(), 'T', ['public'], ['show_given' => true, 'show_email' => true]);
        $this->assertArrayHasKey('given', $anon);
        $this->assertArrayNotHasKey('email', $anon);
        $auth = $this->player()->present($this->row(), 'T', ['public', 'authenticated'], ['show_email' => true]);
        $this->assertArrayHasKey('email', $auth);
        $this->assertArrayNotHasKey('given', $auth);
        $restricted = $this->player()->present($this->row(), 'T', ['public', 'authenticated'], ['show_given' => true, 'show_email' => true, 'restricted' => true]);
        $this->assertArrayNotHasKey('given', $restricted);
        $this->assertArrayNotHasKey('email', $restricted);
        $self = $this->player()->present($this->row(), 'T', ['public', 'self']);
        $this->assertArrayHasKey('given', $self);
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

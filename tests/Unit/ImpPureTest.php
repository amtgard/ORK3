<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pure (DB-free) IMP helpers: the scope route token parser and builder, and
 * tag-name normalization.
 */
final class ImpPureTest extends TestCase
{
    public function test_parse_scope_amtgard(): void
    {
        $this->assertSame(['type' => 'amtgard', 'id' => 0], ImpAccess::parseScope('a'));
    }

    public function test_parse_scope_kingdom(): void
    {
        $this->assertSame(['type' => 'kingdom', 'id' => 12], ImpAccess::parseScope('k12'));
    }

    public function test_parse_scope_park(): void
    {
        $this->assertSame(['type' => 'park', 'id' => 34], ImpAccess::parseScope('p34'));
    }

    public function test_parse_scope_rejects_zero_and_junk(): void
    {
        $this->assertNull(ImpAccess::parseScope('p0'));
        $this->assertNull(ImpAccess::parseScope('k0'));
        $this->assertNull(ImpAccess::parseScope('x9'));
        $this->assertNull(ImpAccess::parseScope(''));
        $this->assertNull(ImpAccess::parseScope('k12x'));
        $this->assertNull(ImpAccess::parseScope('k-3'));
        $this->assertNull(ImpAccess::parseScope('A'));
    }

    public function test_scope_token(): void
    {
        $this->assertSame('k5', ImpAccess::scopeToken(5, 0));
        $this->assertSame('p9', ImpAccess::scopeToken(5, 9));
        $this->assertSame('a', ImpAccess::scopeToken(0, 0));
    }

    public function test_normalize_tag_spaces_and_case(): void
    {
        $this->assertSame('ditch-battle', ImpTag::normalize('  Ditch Battle '));
    }

    public function test_normalize_tag_underscores_and_symbols(): void
    {
        $this->assertSame('arts-sciences', ImpTag::normalize('Arts_&_Sciences'));
    }

    public function test_normalize_tag_may_be_empty(): void
    {
        $this->assertSame('', ImpTag::normalize('--'));
        $this->assertSame('', ImpTag::normalize('  !!  '));
    }

    public function test_normalize_tag_cut_to_40(): void
    {
        $this->assertSame(40, strlen(ImpTag::normalize(str_repeat('a', 60))));
    }
}

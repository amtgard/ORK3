<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AwardProtegeSqlTest extends TestCase
{
    public function testLabelsKeyedByPeerages(): void
    {
        $labels = Award::ProtegePeerageLabels();
        $this->assertSame(Award::ProtegePeerages(), array_keys($labels));
        foreach ($labels as $l) {
            $this->assertSame(['one', 'many', 'to'], array_keys($l));
        }
        $this->assertSame('Person-at-Arms', $labels['Man-At-Arms']['one']);
        $this->assertSame('Apprentice to', $labels['Apprentice']['to']);
    }

    public function testDefaultPredicate(): void
    {
        $p = Award::sqlProtegePredicate();
        $this->assertStringContainsString("COALESCE(alias.peerage, a.peerage) IN ('Squire','Man-At-Arms','Lords-Page','Page','Apprentice')", $p);
        $this->assertStringContainsString('ka.kingdomaward_id IS NULL OR ka.is_title = 1 OR alias.award_id IS NOT NULL', $p);
        $this->assertStringContainsString("LIKE '%woman%at%arms%'", $p);
    }

    public function testApprenticeOnlyDropsWaa(): void
    {
        $p = Award::sqlProtegePredicate('ma', 'a', 'alias', 'ka', ['Apprentice']);
        $this->assertStringContainsString("IN ('Apprentice')", $p);
        $this->assertStringNotContainsString('woman', $p);
    }

    public function testCanonicalOrderAndUnknownDropped(): void
    {
        $p = Award::sqlProtegePredicate('ma', 'a', 'alias', 'ka', ['Page', 'Squire', 'Bogus']);
        $this->assertStringContainsString("IN ('Squire','Page')", $p);
        $this->assertStringNotContainsString('Bogus', $p);
    }

    public function testEmptyList(): void
    {
        $this->assertSame('(1 = 0)', Award::sqlProtegePredicate('ma', 'a', 'alias', 'ka', []));
        $this->assertSame('NULL', Award::sqlProtegePeerage('ma', 'a', 'alias', 'ka', []));
        $this->assertSame('1', Award::sqlProtegeOrder('ma', 'a', 'alias', 'ka', []));
    }

    public function testPeerageExpr(): void
    {
        $this->assertStringContainsString("THEN 'Man-At-Arms'", Award::sqlProtegePeerage());
        $this->assertStringNotContainsString("THEN 'Man-At-Arms'", Award::sqlProtegePeerage('ma', 'a', 'alias', 'ka', ['Apprentice']));
    }

    public function testOrderExpr(): void
    {
        $o = Award::sqlProtegeOrder();
        $this->assertStringContainsString("WHEN 'Squire' THEN 1", $o);
        $this->assertStringContainsString("WHEN 'Apprentice' THEN 5", $o);
        $this->assertStringContainsString('ELSE 6', $o);
    }

    public function testBadAliasThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Award::sqlProtegePredicate('m a');
    }

    public function testCustomAliasesUsed(): void
    {
        $p = Award::sqlProtegePredicate('x', 'y', 'z', 'w');
        $this->assertStringContainsString('x.custom_name', $p);
        $this->assertStringContainsString('y.peerage', $p);
        $this->assertStringContainsString('z.award_id', $p);
        $this->assertStringContainsString('w.is_title', $p);
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CorporaOutlineTest extends TestCase
{
    private const TEXT = <<<'TXT'
        Table of contents
        Article I: Membership
        Section 1: Voting
        1. Voting members must have
        paid dues.
        2. Voting members should attend six times.
        a. Events count once.
        h. Hidden gap.
        i. Ninth letter.
        3. See I.1.2.a and subsection 2.
        a. Tests:
        i. Reeve
        ii. Corpora

        A closing note.
        Article II: Officers
        Section 1: Duties
        1. The Prime Minister may keep the kingdom membership rolls current.
        2. The Regent may keep the kingdom membership rolls current.
        TXT;

    private function nodes(): array
    {
        return CorporaOutline::parse(self::TEXT)['nodes'];
    }

    private function text(array $nodes, string $cite): ?string
    {
        $i = CorporaOutline::indexOf($nodes, $cite);
        return $i < 0 ? null : $nodes[$i]['text'];
    }

    public function testReadsPlainPastedText(): void
    {
        $r = CorporaOutline::parse(self::TEXT);
        $this->assertSame(
            ['I', 'I.1', 'I.1.1', 'I.1.2', 'I.1.2.a', 'I.1.2.h', 'I.1.2.i', 'I.1.3', 'I.1.3.a', 'I.1.3.a.i', 'I.1.3.a.ii', 'I.1.3.a.ii ¶1', 'II', 'II.1', 'II.1.1', 'II.1.2'],
            array_column($r['nodes'], 'cite')
        );
        $this->assertSame('Voting members must have paid dues.', $this->text($r['nodes'], 'I.1.1'), 'wrapped lines are joined');
        $this->assertSame(['The numbering skips ahead at I.1.2.h.'], $r['warnings']);
    }

    public function testApplyingNothingChangesNothing(): void
    {
        $n = $this->nodes();
        $this->assertSame(['nodes' => $n, 'moved' => [], 'added' => [], 'errors' => []], CorporaOutline::apply($n, []));
    }

    public function testStrikingAnItemTakesItsChildrenAndClosesTheGap(): void
    {
        $r = CorporaOutline::apply($this->nodes(), [['op' => 'strike', 'cite' => 'I.1.2']]);
        $this->assertSame('See I.1.2.a and subsection 2.', $this->text($r['nodes'], 'I.1.2'));
        $this->assertSame('Corpora', $this->text($r['nodes'], 'I.1.2.a.ii'));
        $this->assertNull($this->text($r['nodes'], 'I.1.3'));
        $this->assertSame('I.1.2.a.i', $r['moved']['I.1.3.a.i']);
        $this->assertSame('The Prime Minister may keep the kingdom membership rolls current.', $this->text($r['nodes'], 'II.1.1'), 'other lists are untouched');
    }

    public function testInsertionsRenumberAndPublishedGapsStay(): void
    {
        $r = CorporaOutline::apply($this->nodes(), [
            ['op' => 'insert_after', 'cite' => 'I.1.1', 'text' => 'New two.'],
            ['op' => 'insert_under', 'cite' => 'I.1.2', 'text' => 'Last under it.'],
            ['op' => 'insert_under', 'cite' => 'I.1.1', 'text' => 'First child.'],
        ]);
        $this->assertSame('First child.', $this->text($r['nodes'], 'I.1.1.a'));
        $this->assertSame('New two.', $this->text($r['nodes'], 'I.1.2'));
        $this->assertSame('Hidden gap.', $this->text($r['nodes'], 'I.1.3.h'));
        $this->assertSame('Last under it.', $this->text($r['nodes'], 'I.1.3.j'));
        $this->assertSame('See I.1.2.a and subsection 2.', $this->text($r['nodes'], 'I.1.4'));
    }

    public function testStrikeAndInsertInOnePlaceNetsOut(): void
    {
        $r = CorporaOutline::apply($this->nodes(), [['op' => 'strike', 'cite' => 'I.1.2'], ['op' => 'insert_after', 'cite' => 'I.1.2', 'text' => 'Replacement.']]);
        $this->assertSame('Replacement.', $this->text($r['nodes'], 'I.1.2'));
        $this->assertSame('See I.1.2.a and subsection 2.', $this->text($r['nodes'], 'I.1.3'));
        $this->assertSame([], $r['moved']);
    }

    public function testDiffGivesBackBothTexts(): void
    {
        foreach ([['a b c d', 'a x c d e'], ['', 'new words'], ['same', 'same'], ['held no earlier than 15 days', 'held no earlier than one week (7 calendar days)']] as [$a, $b]) {
            $d    = CorporaOutline::diff($a, $b);
            $side = fn (string $skip) => preg_replace('/\s+/', ' ', trim(implode('', array_map(fn ($r) => $r['t'] === $skip ? '' : $r['s'], $d))));
            $this->assertSame([$a, $b], [$side('+'), $side('-')]);
        }
    }

    /** @return list<string> */
    private function says(array $changes, array $meta = []): array
    {
        return array_map(fn ($c) => $c['level'] . ': ' . $c['text'], CorporaOutline::check($this->nodes(), $changes, $meta + ['title' => 'Keep the rolls', 'rationale' => 'x', 'impact' => 'low']));
    }

    public function testChecksCatchWhatAReviewerWould(): void
    {
        $n    = $this->nodes();
        $pm   = ['op' => 'amend', 'cite' => 'II.1.1', 'original' => $this->text($n, 'II.1.1'), 'text' => 'The Prime Minister shall keep the kingdom membership rolls current.'];
        $said = implode("\n", $this->says([$pm]));
        $this->assertStringContainsString('moves from "may" to "shall"', $said);
        $this->assertStringContainsString('II.1.2 has nearly the same wording', $said);

        $strike = implode("\n", $this->says([['op' => 'strike', 'cite' => 'I.1.1', 'original' => $this->text($n, 'I.1.1')]]));
        $this->assertStringContainsString('I.1.3 refers to I.1.2.a', $strike);
        $this->assertStringContainsString('"subsection 2", which becomes', $strike);

        $this->assertStringContainsString('has changed since', implode("\n", $this->says([['original' => 'Old words'] + $pm])));
        $this->assertStringContainsString('changed twice', implode("\n", $this->says([$pm, $pm])));
        $this->assertStringContainsString('names a citation', implode("\n", $this->says([$pm], ['title' => 'Amend II.1.1'])));
        $this->assertSame([], array_filter($this->says([$pm]), fn ($s) => str_starts_with($s, 'block')));
    }
}

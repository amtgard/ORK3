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

    /** The editor numbers the same outline as you type; corpora-outline.test.js runs the same cases. */
    public function testNumbersAsTheEditorDoes(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/corpora-numbering.json'), true, 512, JSON_THROW_ON_ERROR);
        $nodes = CorporaOutline::number(array_column($cases, 'block'));
        $keys  = ['cite' => 1, 'marker' => 1, 'style' => 1, 'depth' => 1];
        $this->assertSame(array_column($cases, 'expect'), array_map(fn ($n) => array_intersect_key($n, $keys), $nodes));
    }

    public function testReadsPlainPastedText(): void
    {
        $r = CorporaOutline::parse(self::TEXT);
        $this->assertSame(
            ['I', 'I.1', 'I.1.1', 'I.1.2', 'I.1.2.a', 'I.1.2.h', 'I.1.2.i', 'I.1.3', 'I.1.3.a', 'I.1.3.a.i', 'I.1.3.a.ii', 'I.1.3.a.ii ¶1', 'II', 'II.1', 'II.1.1', 'II.1.2'],
            array_column($r['nodes'], 'cite')
        );
        $this->assertSame('Voting members must have paid dues.', $this->text($r['nodes'], 'I.1.1'), 'wrapped lines are joined');
        $this->assertSame(['The numbering skips ahead at I.1.2.h.', '1 line outside any article, such as a title page or contents, was left out.'], $r['warnings']);
    }

    public function testApplyingNothingChangesNothing(): void
    {
        $n = $this->nodes();
        $this->assertSame(['nodes' => $n, 'moved' => [], 'added' => [], 'errors' => [], 'struck' => []], CorporaOutline::apply($n, []));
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

    /** Items a and b, then a note belonging to the section, then c: the editor lets a list go on past a note. */
    private function interrupted(): array
    {
        $block = fn ($kind, $depth, $text) => ['kind' => $kind, 'depth' => $depth, 'text' => $text];
        return CorporaOutline::number([
            $block('article', 0, 'One'), $block('section', 1, 'S'), $block('item', 2, 'Zero'), $block('item', 2, 'First'),
            $block('item', 3, 'A'), $block('item', 3, 'B'), $block('para', 2, 'Note'), $block('item', 3, 'C'), $block('item', 2, 'Last'),
        ]);
    }

    public function testANoteInTheMiddleOfAListDoesNotEndIt(): void
    {
        $nodes = $this->interrupted();
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.2', 'I.1.2.a', 'I.1.2.b', 'I.1 ¶1', 'I.1.2.c', 'I.1.3'], array_column($nodes, 'cite'));
        $same = CorporaOutline::apply($nodes, []);
        $this->assertSame([], $same['moved']);
        $this->assertSame($nodes, $same['nodes']);

        $closed = CorporaOutline::apply($nodes, [['op' => 'strike', 'cite' => 'I.1.2.a']]);
        $this->assertSame(['I.1.2.b' => 'I.1.2.a', 'I.1.2.c' => 'I.1.2.b'], $closed['moved']);

        $added = CorporaOutline::apply($nodes, [['op' => 'insert_under', 'cite' => 'I.1.2', 'text' => 'D']]);
        $this->assertSame(['I.1.2.d'], $added['added']);
        $this->assertSame([], $added['moved']);
    }

    public function testStrikingTakesWhatIsUnderAnItemAndNothingElse(): void
    {
        $nodes = $this->interrupted();
        $note  = CorporaOutline::apply($nodes, [['op' => 'strike', 'cite' => 'I.1 ¶1']]);
        $this->assertSame(['I.1 ¶1'], $note['struck']);
        $this->assertSame([], $note['moved']);

        $item = CorporaOutline::apply($nodes, [['op' => 'strike', 'cite' => 'I.1.2']]);
        $this->assertSame(['I.1.2', 'I.1.2.a', 'I.1.2.b', 'I.1.2.c'], $item['struck']);
        $this->assertSame(['I.1.3' => 'I.1.2'], $item['moved']);
        $shown = CorporaOutline::describe($nodes, [['op' => 'strike', 'cite' => 'I.1.2']]);
        $this->assertSame(['I.1.2.a', 'I.1.2.b', 'I.1.2.c'], array_column($shown[0]['children'], 'cite'), 'voters are shown just what goes');
    }

    public function testTextUnderAVeryDeepItemIsMarkedLikeOtherListsThere(): void
    {
        $block = fn ($kind, $depth) => ['kind' => $kind, 'depth' => $depth, 'text' => 'Words'];
        $nodes = CorporaOutline::number([$block('article', 0), $block('section', 1), $block('item', 2), $block('item', 3), $block('item', 4), $block('item', 5), $block('item', 6)]);
        $deep  = $nodes[6]['cite'];
        $this->assertSame('I.1.1.a.i.1.a', $deep);
        $this->assertSame([$deep . '.i'], CorporaOutline::apply($nodes, [['op' => 'insert_under', 'cite' => $deep, 'text' => 'New']])['added']);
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

    private const TABLE = "| Office | Shire | Barony |\n|---|---|---|\n| Monarch | Lord | Baronet |\n| Regent | Esquire | Lord |";

    /** What the editor sends back for provisions it was given. */
    private static function blocks(array $nodes): array
    {
        $prev = [];
        return array_map(function ($n) use (&$prev) {
            $b = ['kind' => $n['kind'], 'depth' => $n['depth'], 'style' => $n['style'], 'text' => $n['text'], 'was' => $n['cite']];
            if ($n['kind'] === 'article' && $n['marker'] === '') {
                $b['label'] = $n['cite'];
            } elseif ($n['marker'] !== '') {
                $b['num'] = CorporaOutline::value(strtolower($n['marker']), $n['style'] === 'roman_upper' ? 'roman' : $n['style']);
            }
            return $b;
        }, $nodes);
    }

    public function testNumberingWhatTheEditorSendsGivesTheSameDocument(): void
    {
        $n = CorporaOutline::parse("Article I: One\nSection 1: A\n1. First\na. Sub\n" . self::TABLE . "\n2. Second\n\nMore words.\n4. Skipped\nAppendix A: Terms\nA term.")['nodes'];
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.1.a', 'I.1.1.a Table 1', 'I.1.2', 'I.1.2 ¶1', 'I.1.4', 'Appendix A', 'Appendix A ¶1'], array_column($n, 'cite'));
        $this->assertSame($n, CorporaOutline::number(self::blocks($n)));

        $moved = CorporaOutline::number([['kind' => 'article', 'text' => 'x'], ['kind' => 'item', 'depth' => 9, 'text' => 'y'], ['kind' => 'nonsense', 'depth' => -4, 'text' => 'z']]);
        $this->assertSame([['I', 0], ['I.1', 2], ['I ¶1', 1]], array_map(fn ($m) => [$m['cite'], $m['depth']], $moved), 'depth is held to what the text around it allows');
    }

    public function testTablesAreReadFromTabsAndComparedByRow(): void
    {
        $n = CorporaOutline::parse("Article I: One\nSection 1: A\n1. First\nOffice\tShire\tBarony\nMonarch\tLord\tBaronet\nRegent\tEsquire\tLord\n2. Next")['nodes'];
        $this->assertSame(self::TABLE, $n[3]['text']);
        $this->assertSame('I.1.2', $n[4]['cite']);

        $new = str_replace(['Esquire', '| Monarch |'], ['Squire', '| Champion | Esquire | Lord |' . "\n" . '| Monarch |'], self::TABLE);
        $this->assertSame(['+', '=', '~'], array_column(CorporaOutline::tableDiff(self::TABLE, $new)['rows'], 't'));
        $this->assertNull(CorporaOutline::tableDiff(self::TABLE, "| a | b |\n| c | d |"), 'different columns have no cell-by-cell comparison');
        $this->assertSame(['head' => ['a|b', 'c'], 'rows' => [['', 'd']]], CorporaOutline::table(CorporaOutline::tableText(['head' => ['a|b', 'c'], 'rows' => [['', 'd']]])));
    }

    public function testAProposalCanAddAndStrikeATable(): void
    {
        $n   = CorporaOutline::parse("Article I: One\nSection 1: A\n1. First\na. Sub\n2. Second")['nodes'];
        $add = ['op' => 'insert_after', 'cite' => 'I.1.1', 'original' => 'First', 'text' => self::TABLE];
        $r   = CorporaOutline::apply($n, [$add]);
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.1 Table 1', 'I.1.1.a', 'I.1.2'], array_column($r['nodes'], 'cite'));
        $this->assertSame([], $r['moved']);
        $back = CorporaOutline::apply($r['nodes'], [['op' => 'strike', 'cite' => 'I.1.1 Table 1', 'original' => self::TABLE]]);
        $this->assertSame(array_column($n, 'cite'), array_column($back['nodes'], 'cite'));
        $this->assertStringContainsString('cannot become a table', CorporaOutline::apply($n, [['op' => 'amend', 'cite' => 'I.1.1', 'text' => self::TABLE]])['errors'][0]);
    }

    public function testLeavesOutContentsPagesHeadersAndPageNumbers(): void
    {
        $page = "Kingdom of Crystal Groves Corpora\n12\n";
        $r    = CorporaOutline::parse("Our Corpora\nArticle I: One\nArticle II: Two\n" . $page . "Article I: One\nSection 1: A\n1. First\n" . $page . "2. Second\n" . str_repeat($page, 4) . "Article II: Two\nSection 1: B\n1. Third");
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.2', 'II', 'II.1', 'II.1.1'], array_column($r['nodes'], 'cite'));
        $this->assertStringContainsString('contents page', implode(' ', $r['warnings']));
        $this->assertStringContainsString('repeats 6 times', implode(' ', $r['warnings']));
    }

    public function testAFragmentPastesWithoutHeadings(): void
    {
        $f = CorporaOutline::fragment("1. First\na. Sub\n2. Second")['nodes'];
        $this->assertSame([['item', 2, 'First'], ['item', 3, 'Sub'], ['item', 2, 'Second']], array_map(fn ($n) => [$n['kind'], $n['depth'], $n['text']], $f));
        $this->assertSame('table', CorporaOutline::fragment(self::TABLE)['nodes'][0]['kind']);
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    public static function edits(): array
    {
        return [
            ['Members shall recieve a sticker.', 'Members shall receive a sticker.', 'typo'],
            ['Members shall recieve a sticker', 'Members shall receive a sticker.', 'typo'],
            ['The the rolls are kept.', 'The rolls are kept.', 'typo'],
            ['A member shal attend.', 'A member shall attend.', 'typo'],
            ['Members  of **the** kingdom.', 'Members of the *kingdom*.', 'typo'],
            ['The Prime Minister keeps the rolls.', 'The Prime Minister maintains the rolls.', 'reason'],
            ['Members may vote.', 'Members shall vote.', 'vote'],
            ['Attend six times.', 'Attend 6 times.', 'vote'],
            ['Attend 6 times.', 'Attend 5 times.', 'vote'],
            ['Members may vote.', 'Members may not vote.', 'vote'],
            ['Members or guests.', 'Members and guests.', 'vote'],
            ['The Monarch decides.', 'The Regent decides.', 'vote'],
            ['Members vote.', '', 'vote'],
            ['The Monarch appoints the Regent.', 'The Regent appoints the Monarch.', 'vote'],
            ['A herald may ask a scribe.', 'A scribe may ask a herald.', 'reason'],
            ['Eligible members attend.', 'Ineligible members attend.', 'vote'],
            ['An unpaid member.', 'A paid member.', 'vote'],
            ['An ineligble member.', 'An ineligible member.', 'typo'],
            ['A member non-resident.', 'A member resident.', 'vote'],
            [self::TABLE, str_replace('Baronet', 'Barronet', self::TABLE), 'vote'],
            [self::TABLE, str_replace('Lord |', 'Duke |', self::TABLE), 'vote'],
            [self::TABLE, self::TABLE . "\n| Champion | Lord | Lord |", 'vote'],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('edits')]
    public function testOnlyWordingThatLeavesTheRuleAloneSkipsAVote(string $old, string $new, string $want): void
    {
        $r = CorporaOutline::correction($old, $new);
        $this->assertSame($want, $r['stop'] !== '' ? 'vote' : ($r['ask'] !== '' ? 'reason' : 'typo'), $r['stop'] . $r['ask']);
    }

    public function testProblemsPointAtWhatNeedsALook(): void
    {
        $say = fn (array $n) => array_map(fn ($p) => $p['cite'] . ' ' . $p['level'] . ': ' . $p['text'], CorporaOutline::problems($n));
        $n   = CorporaOutline::parse("Article I: One\nSection 1: A\n1. See I.1.2 and I.1.9\n2. Second\n4. The the end")['nodes'];
        $b   = self::blocks($n);
        $this->assertSame(['I.1.1 warn: Refers to I.1.9, which does not exist.', 'I.1.4 info: The numbering skips ahead here.', 'I.1.4 info: It says "The the".'], $say($n));

        // Something new ahead of item 2 moves it, and the reference is told so.
        array_splice($b, 3, 0, [['kind' => 'item', 'depth' => 2, 'text' => '']]);
        unset($b[4]['num'], $b[5]['num']);
        $n = CorporaOutline::number($b);
        $this->assertContains('I.1.1 moved: Refers to I.1.2, which is now I.1.3.', $say($n));
        $this->assertContains('I.1.2 block: This has no text.', $say($n));
        $r = CorporaOutline::followMoves($n, CorporaOutline::renumbered($n));
        $this->assertSame('See I.1.3 and I.1.9', $r['nodes'][2]['text']);
    }

    public function testCompareListsWhatWasRewordedAddedAndRemovedButNotRenumbering(): void
    {
        $a = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Alpha comes first here\n2. Bravo is the second line\n3. Charlie\n4. Delta")['nodes'];
        $b = CorporaOutline::parse("Article I: One\nSection 1: A\n1. A wholly different opening\n2. Alpha comes first here\n3. Bravo is the second rule\n4. Delta")['nodes'];
        $r = CorporaOutline::compare($a, $b);
        $this->assertSame([['added', 'I.1.1'], ['changed', 'I.1.3'], ['removed', 'I.1.3']], array_map(fn ($c) => [$c['type'], $c['cite']], $r['changes']));
        $this->assertSame(2, $r['renumbered']);
    }

    public function testTrackingKeepsStruckTextInPlace(): void
    {
        $n = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Alpha\na. Sub\n2. Bravo\n3. Charlie")['nodes'];
        $r = CorporaOutline::apply($n, [
            ['op' => 'strike', 'cite' => 'I.1.1', 'by' => 7], ['op' => 'amend', 'cite' => 'I.1.2', 'text' => 'Bravo!', 'by' => 8], ['op' => 'insert_after', 'cite' => 'I.1.3', 'text' => 'Delta', 'by' => 8],
        ], true);
        $got = array_map(fn ($x) => [$x['cite'], $x['was'], $x['change'] ?? '', $x['by']], array_slice($r['nodes'], 2));
        $this->assertSame([['', 'I.1.1', 'struck', 7], ['', 'I.1.1.a', 'struck', 7], ['I.1.1', 'I.1.2', 'amended', 8], ['I.1.2', 'I.1.3', '', null], ['I.1.3', '', 'added', 8]], $got);
        $this->assertSame('Bravo', $r['nodes'][4]['before']);
    }

    public function testANumberUsedTwiceStaysMarkedAfterAChange(): void
    {
        $it = fn (int $depth, int $num, string $text) => ['kind' => 'item', 'depth' => $depth, 'num' => $num, 'text' => $text];
        $n  = CorporaOutline::number([['kind' => 'article', 'text' => 'One'], ['kind' => 'section', 'text' => 'A'], $it(2, 1, 'Alpha'), $it(2, 2, 'Bravo'), $it(2, 2, 'Bravo again'), $it(3, 1, 'Sub'), $it(2, 3, 'Charlie')]);
        $this->assertContains('I.1.2 (2).a', array_column($n, 'cite'));
        $r = CorporaOutline::apply($n, [['op' => 'strike', 'cite' => 'I.1.1']]);
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.1 (2)', 'I.1.1 (2).a', 'I.1.2'], array_column($r['nodes'], 'cite'));
    }

    public function testAnAdditionNeedsAPlaceThatHasANumberAndIsStillThere(): void
    {
        $n = CorporaOutline::number([['kind' => 'article', 'label' => 'Preamble', 'text' => ''], ['kind' => 'article', 'text' => 'One'], ['kind' => 'section', 'text' => 'A'],
            ['kind' => 'item', 'depth' => 2, 'text' => 'Dues are six dollars'], ['kind' => 'item', 'depth' => 2, 'text' => 'Tunics must have no holes']]);
        $say = fn (array $c) => implode(' ', array_column(array_filter(CorporaOutline::check($n, [$c], ['title' => 'T', 'rationale' => 'R', 'impact' => 'low']), fn ($x) => $x['level'] === 'block'), 'text'));
        $this->assertStringContainsString('cannot follow Preamble', $say(['op' => 'insert_after', 'cite' => 'Preamble', 'original' => '', 'text' => 'New']));
        $this->assertSame('', $say(['op' => 'insert_after', 'cite' => 'I.1.1', 'original' => 'Dues are five dollars', 'text' => 'New']), 'reworded, the same rule');
        $this->assertStringContainsString('not the provision', $say(['op' => 'insert_after', 'cite' => 'I.1.1', 'original' => 'Tunics must have no holes', 'text' => 'New']));
        $this->assertStringContainsString('not the provision', $say(['op' => 'insert_under', 'cite' => 'I.1.1', 'original' => 'The Champion runs the armory', 'text' => 'New']));
    }

    public function testReferencesAnOfficerCorrectedAreLeftAlone(): void
    {
        $n = CorporaOutline::number([['kind' => 'article', 'text' => 'One'], ['kind' => 'section', 'text' => 'A'], ['kind' => 'item', 'depth' => 2, 'text' => 'New'],
            ['kind' => 'item', 'depth' => 2, 'text' => 'Old', 'was' => 'I.1.1'], ['kind' => 'item', 'depth' => 2, 'text' => 'See I.1.2', 'was' => 'I.1.2'], ['kind' => 'item', 'depth' => 2, 'text' => 'And I.1.1', 'was' => 'I.1.3']]);
        $r = CorporaOutline::followMoves($n, CorporaOutline::renumbered($n), [4]);
        $this->assertSame([[5], 'See I.1.2', 'And I.1.2'], [$r['changed'], $r['nodes'][4]['text'], $r['nodes'][5]['text']]);
    }

    public function testNewWordingKeepsTheNumbersItsAuthorWrote(): void
    {
        $n    = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Alpha\n2. Bravo\n3. As in I.1.2")['nodes'];
        $r    = CorporaOutline::apply($n, [['op' => 'strike', 'cite' => 'I.1.1'], ['op' => 'insert_after', 'cite' => 'I.1.3', 'text' => 'Also I.1.2']], true);
        $live = CorporaOutline::followMoves($r['nodes'], $r['moved'])['nodes'];
        $this->assertSame(['As in I.1.1', 'Also I.1.2'], [$live[4]['text'], $live[5]['text']]);
        $this->assertSame(['moves', 'unsure'], array_column(CorporaOutline::brokenReferences($r['nodes'], $r['moved'], $r['struck']), 'kind'));
    }

    public function testAReferenceToAWholeArticleFollowsIt(): void
    {
        $n    = CorporaOutline::parse("Article I: One\nSection 1: A\n1. See Article II for detail, or Article II.1.1, or Article II, Section 1.1.\nArticle II: Two\nSection 1: B\n1. Bravo")['nodes'];
        $live = CorporaOutline::followMoves($n, ['II' => 'III', 'II.1' => 'III.1', 'II.1.1' => 'III.1.1', 'III' => 'IV', 'III.1.1' => 'IV.1.1'])['nodes'];
        $this->assertSame('See Article III for detail, or Article III.1.1, or Article III, Section 1.1.', $live[2]['text']);
    }

    public function testTextAddedInsideAStruckItemIsAnError(): void
    {
        $n = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Alpha\n2. Bravo\n  a. Bravo one")['nodes'];
        $r = CorporaOutline::apply($n, [['op' => 'insert_after', 'cite' => 'I.1.2.a', 'text' => 'New'], ['op' => 'strike', 'cite' => 'I.1.2']]);
        $this->assertStringContainsString('inside I.1.2, which is also being struck', implode(' ', $r['errors']));
    }

    public function testListsPastZ(): void
    {
        foreach ([['aa', 'bb'], ['aa', 'ab']] as $more) {
            $r = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Alpha\n" . implode("\n", array_map(fn ($l) => "  $l. Item $l", array_merge(range('a', 'z'), $more))) . "\n2. Tail");
            $this->assertSame(['I.1.1.z', 'I.1.1.aa', 'I.1.1.ab', 'I.1.2'], array_column(array_slice($r['nodes'], -4), 'cite'));
            $this->assertCount($more[1] === 'bb' ? 1 : 0, $r['warnings']);
        }
        $n = CorporaOutline::parse("Article I: One\nSection 1: A\n1. What we aim\nto. and so on")['nodes'];
        $this->assertCount(3, $n, 'a wrapped word is not an item');
    }

    public function testAnImportSaysWhatItLeftOutAndKeepsNarrowTables(): void
    {
        $r = CorporaOutline::parse("Article I: One\nSection 1: A\n1. Fees *(see the handbook)*\n\n| Award |\n|---|\n| Griffon |\n| Dragon |");
        $this->assertStringContainsString('(see the handbook)', $r['warnings'][0]);
        $this->assertSame("| Award |\n|---|\n| Griffon |\n| Dragon |", end($r['nodes'])['text']);
        $this->assertSame(end($r['nodes'])['text'], CorporaOutline::cleanInput(end($r['nodes'])['text']));
    }
}

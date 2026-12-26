<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CorporaProposalTest extends TestCase
{
    use BallotFixture;

    private Corpora $c;
    private int $doc = 0;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->c = new Corpora();
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "corpora_document SET status = 'retired' WHERE kingdom_id = 17 AND status = 'current'");
        $this->doc = $this->c->importDocument($this->pm, 17, ['label' => 'v1', 'text' => self::CORPORA])['document_id'];
        $this->c->makeCurrent($this->pm, $this->doc);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
    }

    private function draft(int $author, string $title, array $changes): int
    {
        $id = $this->c->createProposal($author, 17);
        $this->c->saveProposal($author, $id, ['title' => $title, 'rationale' => 'Because', 'impact' => 'low', 'changes' => $changes]);
        return $id;
    }

    private function original(string $cite, ?int $document = null): string
    {
        $n = $this->c->document($document ?? $this->doc)['nodes'];
        return $n[CorporaOutline::indexOf($n, $cite)]['text'];
    }

    private function amend(string $cite, string $text): array
    {
        return ['op' => 'amend', 'cite' => $cite, 'original' => $this->original($cite), 'text' => $text];
    }

    public function testFromIdeaToTheNextVersion(): void
    {
        $author = $this->voter('author');
        $m1     = $this->voter('mem1');
        $m2     = $this->voter('mem2');
        $this->c->setCommitteeMember($this->pm, 17, $m1, true, true);
        $this->c->setCommitteeMember($this->pm, 17, $m2, true);

        $id = $this->draft($author, 'Online events no longer count', [['op' => 'strike', 'cite' => 'I.1.2.b', 'original' => $this->original('I.1.2.b')]]);
        $this->assertNull($this->c->proposal($id, $m1), 'a draft is private');
        $this->c->submitProposal($author, $id);
        $this->c->review($m1, $id, 'forward', '');
        $this->refused('needs 2', fn () => $this->c->review($m1, $id, 'finalized', ''));
        $this->c->review($m2, $id, 'forward', 'Good');

        // An edit by the committee resets the votes it had.
        $this->c->saveProposal($m1, $id, ['summary' => 'Strikes one line']);
        $this->assertSame(0, $this->c->proposal($id, $m1)['tally']['forward']);
        $this->c->review($m1, $id, 'forward', '');
        $this->c->review($m2, $id, 'forward', '');
        $this->c->review($m1, $id, 'finalized', '');
        $this->assertSame('finalized', $this->c->proposal($id, 0)['status'], 'public once forwarded');

        $b   = new Ballot();
        $bid = $b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $it  = $b->saveItem($this->pm, $bid, ['item_type' => 'corpora', 'proposal_id' => $id]);
        $this->assertSame('scheduled', $this->c->proposal($id, 0)['status']);
        $b->update($this->pm, $bid, ['emergency_basis' => 'petition', 'vote_open_at' => self::in('+1 day'), 'vote_close_at' => self::in('+2 days')]);
        $b->post($this->pm, $bid);
        $this->openNow($bid);
        $b->load($bid);
        $b->cast($author, $bid, [$it => 'yes']);
        $this->closeNow($bid);
        $b->certify($this->pm, $bid);
        $this->assertSame('passed', $this->c->proposal($id, 0)['status']);

        // Certifying tells the committee, and a draft written from it can be put back.
        $told = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "notification WHERE mundane_id = $m1 AND link LIKE '%Ballot/integrate/17'")->fetchColumn();
        $this->assertSame(1, $told);
        $t     = $this->c->tracked(17);
        $next  = $this->c->integrate($m1, 17, [$id], 'v2', $t['document']['revision'], false);
        $nodes = $this->c->document($next)['nodes'];
        $this->assertSame(-1, CorporaOutline::indexOf($nodes, 'I.1.2.b'));
        $this->assertSame([], $this->c->awaitingIncorporation(17));
        $this->c->deleteDraftDocument($this->pm, $next);
        $this->assertCount(1, $this->c->awaitingIncorporation(17), 'deleting the draft puts them back');

        $this->refused('Only the corpora committee', fn () => $this->c->integrate($author, 17, [$id], 'v2', $t['document']['revision'], true));
        $this->refused('corpora changed', fn () => $this->c->integrate($m1, 17, [$id], 'v2', 'stale', true));
        $v2 = $this->c->integrate($m1, 17, [$id], 'v2', $t['document']['revision'], true);
        $this->assertSame($v2, (int) $this->c->currentDocument(17)['document_id']);
        $this->assertSame(['voted', 'version'], array_slice(array_column($this->c->changeLog(17), 'kind'), 0, 2));
        $this->refused('have not been written in', fn () => $this->c->integrate($m1, 17, [$id], 'v3', $this->c->currentDocument(17)['revision'], true));
    }

    public function testTwoPassedProposalsForOneProvisionNeedAPerson(): void
    {
        $a = $this->voter('author');
        foreach (['eight', 'ten'] as $n) {
            $id = $this->draft($a, 'Attend ' . $n . ' times', [$this->amend('I.1.2', 'Voting members should attend ' . $n . ' times.')]);
            $this->c->setVoteStatus($id, 'passed');
        }
        $t             = $this->c->tracked(17);
        [$eight, $ten] = $t['proposals'];
        $this->assertSame([true, false], [$eight['on'], $ten['on']]);
        $this->assertStringContainsString('also changed by', $ten['held']);
        $rev = $t['document']['revision'];
        $this->refused('also changed by', fn () => $this->c->integrate($this->pm, 17, [$eight['proposal_id'], $ten['proposal_id']], 'v2', $rev, true));

        // Either one alone goes in, and the other then no longer matches the text.
        $this->assertSame('', $this->c->tracked(17, [$ten['proposal_id']])['proposals'][1]['held']);
        $this->c->integrate($this->pm, 17, [$ten['proposal_id']], 'v2', $rev, true);
        $this->assertStringContainsString('no longer reads', $this->c->tracked(17)['proposals'][0]['held']);
        $this->refused('This is public', fn () => $this->c->settle($this->pm, 17, $eight['proposal_id'], ' '));
        $this->c->settle($this->pm, 17, $eight['proposal_id'], 'The later vote for ten replaced it');
        $this->assertSame([], $this->c->awaitingIncorporation(17));
    }

    public function testATypoIsFixedInPlaceLoggedAndUndone(): void
    {
        $member = $this->voter('mem1');
        $author = $this->voter('author');
        $this->c->setCommitteeMember($this->pm, 17, $member, true);
        $old   = $this->original('I.1.2');
        $new   = $old . '.';
        $draft = $this->c->startDraft($this->pm, 17, 'v2', $this->doc);
        $pid   = $this->draft($author, 'Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);

        $this->refused('Only the corpora committee', fn () => $this->c->fix($author, $this->doc, 'I.1.2', $old, $new, ''));
        $this->refused('needs a proposal', fn () => $this->c->fix($member, $this->doc, 'I.1.2', $old, str_replace('six', 'ten', $old), ''));
        $this->refused('Say why', fn () => $this->c->fix($member, $this->doc, 'I.1.2', $old, str_replace('attend', 'come', $old), ''));
        $this->c->fix($member, $this->doc, 'I.1.2', $old, $new, '');
        $this->assertSame($new, $this->original('I.1.2'));
        $this->refused('has changed since', fn () => $this->c->fix($member, $this->doc, 'I.1.2', $old, $new . '.', ''));

        // Drafts and open proposals quoting it follow, so nothing goes stale.
        $this->assertStringContainsString(json_encode($new), json_encode($this->c->document($draft)['nodes']));
        $this->c->submitProposal($author, $pid);

        $log = $this->c->changeLog(17)[0];
        $this->assertSame(['fix', 'I.1.2', true], [$log['kind'], $log['cite'], $log['undoable']]);
        $this->c->undoFix($member, (int) $log['change_id']);
        $this->assertSame($old, $this->original('I.1.2'));
        $this->refused('already undone', fn () => $this->c->undoFix($member, (int) $log['change_id']));
    }

    public function testTheEditorSavesDraftsOnlyAndNoticesAnotherEditor(): void
    {
        $draft  = $this->c->startDraft($this->pm, 17, 'v2');
        $rev    = $this->c->document($draft)['revision'];
        $blocks = [['kind' => 'article', 'text' => 'One'], ['kind' => 'section', 'text' => 'A'], ['kind' => 'item', 'depth' => 2, 'text' => '']];
        $r      = $this->c->saveOutline($this->pm, $draft, $rev, $blocks);
        $this->refused('Someone else changed', fn () => $this->c->saveOutline($this->pm, $draft, $rev, $blocks));
        $this->c->saveOutline($this->pm, $draft, $rev, $blocks, true);
        $this->refused('I.1.1: This has no text', fn () => $this->c->makeCurrent($this->pm, $draft));
        $this->refused('Only a draft', fn () => $this->c->saveOutline($this->pm, $this->doc, $r['revision'], $blocks));
        $this->refused('Only kingdom officers', fn () => $this->c->saveOutline($this->voter('ann'), $draft, $r['revision'], $blocks));

        // Item 1 moves to 2; the reference waits, blocks publishing, then follows.
        $blocks[2] = ['kind' => 'item', 'depth' => 2, 'text' => 'New'];
        $blocks[]  = ['kind' => 'item', 'depth' => 2, 'text' => 'Old one', 'was' => 'I.1.1'];
        $blocks[]  = ['kind' => 'item', 'depth' => 2, 'text' => 'See I.1.1', 'was' => 'I.1.2'];
        $r         = $this->c->saveOutline($this->pm, $draft, '', $blocks, true);
        $this->refused('References to renumbered', fn () => $this->c->makeCurrent($this->pm, $draft));
        $r = $this->c->saveOutline($this->pm, $draft, $r['revision'], $blocks, false, true);
        $this->assertSame([4 => 'See I.1.2'], $r['texts']);
        $this->c->makeCurrent($this->pm, $draft);
        $this->assertArrayNotHasKey('was', $this->c->currentDocument(17)['nodes'][4]);
    }

    public function testVotingOnACorporaChangeNeedsNoCorporaOnFile(): void
    {
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'corpora_document WHERE document_id = ' . $this->doc);
        $this->assertNull($this->c->currentDocument(17));
        $author = $this->voter('author');

        // The proposal route, quoting the wording.
        $id = $this->draft($author, 'Attend more', []);
        $this->c->saveProposal($author, $id, ['changes' => [['op' => 'amend', 'cite' => 'Article I, Section 1', 'original' => '', 'text' => 'Attend ten times.']]]);
        $this->refused('Paste the current wording', fn () => $this->c->submitProposal($author, $id));
        $this->c->saveProposal($author, $id, ['changes' => [['op' => 'amend', 'cite' => 'Article I, Section 1', 'original' => 'Attend six times.', 'text' => 'Attend ten times.']]]);
        $this->c->submitProposal($author, $id);
        $this->c->review($this->pm, $id, 'finalized', '');
        $this->assertStringContainsString('Attend **ten** times.', Corpora::asMarkdown($this->c->proposal($id, 0)));

        // Straight onto the agenda: with wording, and as nothing but a title.
        $b     = new Ballot();
        $bid   = $b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $items = [
            $b->saveItem($this->pm, $bid, ['item_type' => 'corpora', 'proposal_id' => $id]),
            $b->saveItem($this->pm, $bid, ['item_type' => 'corpora', 'title' => 'Drop the fee', 'cite' => 'II.4', 'original' => 'A fee is due.', 'link' => 'https://example.org/p']),
            $b->saveItem($this->pm, $bid, ['item_type' => 'corpora', 'title' => 'Adopt the new corpora']),
        ];
        $this->refused('title', fn () => $b->saveItem($this->pm, $bid, ['item_type' => 'corpora']));
        $shown = array_column($b->items($b->load($bid)), null, 'item_id');
        $this->assertSame('STRIKE II.4:', $shown[$items[1]]['snapshot']['described'][0]['instruction']);
        $this->assertNull($shown[$items[2]]['snapshot']);
        $b->saveItem($this->pm, $bid, ['item_id' => $items[1], 'title' => 'Lower the fee', 'cite' => 'II.4', 'original' => 'A fee is due.', 'text' => 'A small fee is due.']);
        $this->assertSame('amend', array_column($b->items($b->load($bid)), null, 'item_id')[$items[1]]['snapshot']['quoted']['op']);

        // Adding a corpora later leaves what was quoted alone.
        $this->doc = $this->c->importDocument($this->pm, 17, ['label' => 'v1', 'text' => self::CORPORA])['document_id'];
        $this->c->makeCurrent($this->pm, $this->doc);

        $b->update($this->pm, $bid, ['emergency_basis' => 'petition', 'vote_open_at' => self::in('+1 day'), 'vote_close_at' => self::in('+2 days')]);
        $b->post($this->pm, $bid);
        $this->openNow($bid);
        $b->load($bid);
        $b->cast($author, $bid, array_fill_keys($items, 'yes'));
        $this->closeNow($bid);
        $b->certify($this->pm, $bid);
        $this->assertSame(['passed', 'passed', 'passed'], array_column($b->items($b->load($bid)), 'outcome'));
        $this->assertSame('passed', $this->c->proposal($id, 0)['status']);
        $this->assertSame([], $this->c->awaitingIncorporation(17), 'nothing is asked to be written into a corpora it was not written against');
    }

    /** What the page reads out of a Word file or PDF is posted as an outline. */
    public function testAFileReadInTheBrowserBecomesADraft(): void
    {
        $file = fn (array $blocks) => $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'text' => '', 'blocks' => json_encode($blocks)]);
        $r    = $file([
            ['kind' => 'article', 'text' => 'Membership'], ['kind' => 'section', 'text' => 'Voting'], ['kind' => 'item', 'depth' => 2, 'style' => 'num', 'num' => 0, 'text' => 'Pay <b>dues</b>.'],
            ['kind' => 'item', 'depth' => 3, 'style' => 'alpha', 'num' => 3, 'text' => 'On time.', 'was' => 'X.9'], ['kind' => 'nonsense', 'text' => ['a'], 'label' => 5],
        ]);
        $doc = $this->c->document($r['document_id']);
        $this->assertSame(['draft', 'v2'], [$doc['status'], $doc['label']]);
        $this->assertSame(['I', 'I.1', 'I.1.1', 'I.1.1.c'], array_slice(array_column($doc['nodes'], 'cite'), 0, 4));
        $this->assertSame([], $r['warnings']);
        foreach (['{', '[]', '"x"', '[{"kind":"item","text":"No article"}]'] as $bad) {
            $this->refused('could not be read', fn () => $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'blocks' => $bad]));
        }
        $this->refused('too long', fn () => $file(array_fill(0, 6001, ['kind' => 'article', 'text' => 'A'])));
        $this->refused('Choose a Word file', fn () => $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'text' => ' ', 'blocks' => '']));
        $this->refused('Only kingdom officers', fn () => $this->c->importDocument($this->voter('ann'), 17, ['label' => 'x', 'blocks' => '[]']));
    }

    private function text(int $doc, string $cite): string
    {
        return array_column($this->c->document($doc)['nodes'], 'text', 'cite')[$cite] ?? '';
    }

    public function testADraftOfAnEarlierVersionNamesWhatItDropsAndPutsItBack(): void
    {
        $id = $this->forwarded('Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $this->c->setVoteStatus($id, 'passed');
        $v2 = $this->c->integrate($this->pm, 17, [$id], 'v2', $this->c->tracked(17)['document']['revision'], true);

        $old = $this->c->startDraft($this->pm, 17, 'v3', $this->doc);
        $doc = $this->c->document($old);
        $this->assertSame($v2, (int) $this->c->overtaken($doc)['document_id']);
        $this->assertSame([$id => 'Attend more'], $this->c->dropped($doc));
        $this->refused('not made from v2', fn () => $this->c->makeCurrent($this->pm, $old));
        $this->c->makeCurrent($this->pm, $old, true);
        $this->assertSame([$id], array_map('intval', array_column($this->c->awaitingIncorporation(17), 'proposal_id')));

        // A draft of the version that has it needs no warning about it, and takes it off the list again.
        $next = $this->c->startDraft($this->pm, 17, 'v4', $v2);
        $copy = $this->c->startDraft($this->pm, 17, 'v4b', $next);
        $this->assertSame([], $this->c->dropped($this->c->document($copy)), 'a copy of a draft counts from where that draft came from');
        $this->c->makeCurrent($this->pm, $next, true);
        $this->assertSame([], $this->c->awaitingIncorporation(17));
        $this->assertNull($this->c->overtaken($this->c->document($this->c->startDraft($this->pm, 17, 'v5', $next))));
    }

    public function testNothingChangesWhileSomeoneElseHoldsIt(): void
    {
        $draft = $this->c->startDraft($this->pm, 17, 'v2', $this->doc);
        $held  = fn (callable $do) => $this->whileHeld('corpora_document', 'document_id', $draft, $do);
        $held(fn () => $this->c->deleteDraftDocument($this->pm, $draft));
        $this->assertSame('draft', $this->c->document($draft)['status']);
        $held(fn () => $this->c->makeCurrent($this->pm, $draft));
        $this->assertSame($this->doc, (int) $this->c->currentDocument(17)['document_id']);
        $this->c->makeCurrent($this->pm, $draft);
        $this->refused('Only a draft', fn () => $this->c->deleteDraftDocument($this->pm, $draft));

        $a  = $this->voter('author');
        $id = $this->draft($a, 'Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $this->whileHeld('corpora_proposal', 'proposal_id', $id, fn () => $this->c->submitProposal($a, $id));
        $this->whileHeld('corpora_proposal', 'proposal_id', $id, fn () => $this->c->withdrawProposal($a, $id));
        $this->whileHeld('corpora_proposal', 'proposal_id', $id, fn () => $this->c->saveProposal($a, $id, ['title' => 'Other']));
        $this->c->submitProposal($a, $id);
        $this->assertSame('submitted', $this->c->proposal($id, $a)['status']);

        $now = $this->c->startDraft($this->pm, 17, 'v3', $draft);
        $fix = fn () => $this->c->fix($this->pm, $draft, 'I.1.2.b', 'Online events count.', 'On-line events count.', 'Spelling');
        foreach (['corpora_document' => $draft, 'corpora_proposal' => $id] as $table => $row) {
            $this->whileHeld($table, $table === 'corpora_document' ? 'document_id' : 'proposal_id', $row, $fix);
        }
        $this->whileHeld('corpora_document', 'document_id', $now, $fix);
        $this->assertStringContainsString('Online events', $this->original('I.1.2.b', $draft), 'all of it waits, or a draft would bring the old words back');
    }

    public function testAVoteOnWordingThatHasChangedIsRefused(): void
    {
        $m = $this->voter('member');
        $this->c->setCommitteeMember($this->pm, 17, $m, true);
        $a  = $this->voter('author');
        $id = $this->draft($a, 'Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $this->c->submitProposal($a, $id);
        $seen = $this->c->proposal($id, $m)['revision'];
        $now  = $this->c->saveProposal($this->pm, $id, ['changes' => [$this->amend('I.1.2', 'Voting members should attend twelve times.')]])['revision'];
        $this->refused('has changed since you opened it', fn () => $this->c->review($m, $id, 'forward', '', $seen));
        $this->c->review($m, $id, 'comment', 'Why ten?', $seen);
        $this->c->review($m, $id, 'forward', '', $now);
        $this->assertSame(1, $this->c->proposal($id, $m)['tally']['forward']);
    }

    public function testATypoFixReachesAProposalWrittenIntoADraftButNotTheRecord(): void
    {
        $this->c->makeCurrent($this->pm, $typo = $this->c->importDocument($this->pm, 17, ['label' => 'v1a', 'text' => str_replace('should attend', 'shuold attend', self::CORPORA)])['document_id'], true);
        $change = ['op' => 'amend', 'cite' => 'I.1.2', 'original' => 'Voting members shuold attend six times.', 'text' => 'Voting members should attend ten times.'];
        $in     = $this->forwarded('Attend more', [$change]);
        $lost   = $this->forwarded('Voted down', [$change]);
        $this->c->setVoteStatus($in, 'passed');
        $this->c->setVoteStatus($lost, 'failed');
        $draft = $this->c->integrate($this->pm, 17, [$in], 'v2', $this->c->tracked(17)['document']['revision'], false);
        $this->c->fix($this->pm, $typo, 'I.1.2', $change['original'], 'Voting members should attend six times.', 'Spelling');
        $this->c->deleteDraftDocument($this->pm, $draft);
        $this->assertSame('', $this->c->tracked(17)['proposals'][0]['held']);
        $this->assertSame($change['original'], $this->c->proposal($lost, 0)['changes'][0]['original']);
    }

    public function testEmojiInADraftSurviveAndDoNotLookLikeAnotherEdit(): void
    {
        $draft = $this->c->startDraft($this->pm, 17, 'v2', $this->doc);
        $doc   = $this->c->document($draft);
        $doc['nodes'][2]['text'] = "Dues \u{1F409} are owed.";
        $r = $this->c->saveOutline($this->pm, $draft, $doc['revision'], $doc['nodes']);
        $this->assertSame("Dues \u{1F409} are owed.", $this->text($draft, 'I.1.1'));
        $this->assertSame($this->c->document($draft)['revision'], $r['revision']);
        $this->c->saveOutline($this->pm, $draft, $r['revision'], $doc['nodes']);
    }

    public function testAStaleQuoteStopsSubmission(): void
    {
        $a  = $this->voter('author');
        $id = $this->draft($a, 'Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $v2 = $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'text' => str_replace('six times', 'seven times', self::CORPORA)]);
        $this->c->makeCurrent($this->pm, $v2['document_id']);
        $this->refused('has changed since this was drafted', fn () => $this->c->submitProposal($a, $id));
    }

    /** @return array{0: int, 1: int} an Althing and the item on it */
    private function agenda(array $item, string $type = 'kingdom'): array
    {
        $b  = new Ballot();
        $id = $b->create($this->pm, ['kind' => 'althing', 'scope_type' => $type, 'scope_id' => $type === 'park' ? $this->parkId : 17]);
        return [$id, $b->saveItem($this->pm, $id, $item)];
    }

    private function forwarded(string $title, array $changes): int
    {
        $id = $this->draft($this->voter('author' . count($this->fx['mundane'])), $title, $changes);
        $this->c->setVoteStatus($id, 'finalized');
        return $id;
    }

    private function statusOf(int $proposal): string
    {
        return (string) $this->pdo->query('SELECT status FROM ' . DB_PREFIX . "corpora_proposal WHERE proposal_id = $proposal")->fetchColumn();
    }

    public function testAParkCannotVoteOnTheKingdomsCorpora(): void
    {
        $this->officer($this->pm, AUTH_PARK, $this->parkId);
        $id = $this->forwarded('Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        foreach ([['item_type' => 'corpora', 'proposal_id' => $id], ['item_type' => 'discussion', 'about_id' => $id]] as $item) {
            $this->refused('Only the kingdom', fn () => $this->agenda($item, 'park'));
        }
        $this->assertSame('finalized', $this->statusOf($id));
    }

    public function testAProposalIsCarriedOnceAsItReadsNow(): void
    {
        $b  = new Ballot();
        $id = $this->forwarded('Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        [$talk, $item] = $this->agenda(['item_type' => 'discussion', 'about_id' => $id]);
        $b->update($this->pm, $talk, ['meeting_at' => self::in('+40 days'), 'override_note' => 'x']);
        $b->post($this->pm, $talk);
        $new = $b->carry($this->pm, $item);
        $this->refused('on the agenda of', fn () => $b->carry($this->pm, $item));

        // Taking it off one agenda leaves it on the other.
        $b->cancel($this->pm, $talk, 'Rained out');
        $this->assertSame('scheduled', $this->statusOf($id));
        $b->cancel($this->pm, $new, '');
        $this->assertSame('finalized', $this->statusOf($id));

        $this->c->setVoteStatus($id, 'passed');
        $item = $b->items($b->load($talk))[0];
        $this->assertSame('This proposal has passed.', $b->carryBlock($item));
    }

    public function testAnAdditionOrAStrikeIsHeldBackWhenWhatVotersSawHasMoved(): void
    {
        $after = $this->forwarded('Count feasts', [['op' => 'insert_after', 'cite' => 'I.1.2.a', 'original' => $this->original('I.1.2.a'), 'text' => 'A feast counts once.']]);
        $all   = $this->forwarded('Drop attendance', [['op' => 'strike', 'cite' => 'I.1.2', 'original' => $this->original('I.1.2')]]);
        foreach ([$after, $all] as $p) {
            $this->agenda(['item_type' => 'corpora', 'proposal_id' => $p]);
            $this->c->setVoteStatus($p, 'passed');
        }
        $this->assertSame('', $this->c->tracked(17, [$all])['proposals'][1]['held']);
        // A typo put right under it is not a change to what they agreed to.
        $this->c->fix($this->pm, $this->doc, 'I.1.2.b', 'Online events count.', 'On-line events count.', 'Spelling');
        $this->assertSame('', $this->c->tracked(17, [$all])['proposals'][1]['held']);

        $text = str_replace("  a. A kingdom event counts once.\n", "  a. A park day counts once.\n  b. A kingdom event counts once.\n", str_replace('  b. Online', '  c. Online', self::CORPORA));
        $this->c->makeCurrent($this->pm, $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'text' => $text])['document_id']);
        $held = array_column($this->c->tracked(17)['proposals'], 'held', 'proposal_id');
        $this->assertStringContainsString('a different provision', $held[$after]);
        $this->assertStringContainsString('has changed since voters agreed', $held[$all]);
    }

    public function testAnOldDraftDoesNotSilentlyUndoANewerVersion(): void
    {
        $old = $this->c->startDraft($this->pm, 17, 'v2', $this->doc);
        $new = $this->c->startDraft($this->pm, 17, 'v3', $this->doc);
        $this->c->makeCurrent($this->pm, $new);
        $this->assertSame('v3', $this->c->overtaken($this->c->document($old))['label']);
        $this->refused('would undo what v3 changed', fn () => $this->c->makeCurrent($this->pm, $old));
        $this->c->makeCurrent($this->pm, $old, true);
        $this->assertSame($old, (int) $this->c->currentDocument(17)['document_id']);
        $this->c->makeCurrent($this->pm, $new);
    }

    public function testAForwardedProposalCanBeSentBackAndTwoEditorsAreNoticed(): void
    {
        $id = $this->forwarded('Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $this->c->setCommitteeMember($this->pm, 17, $m = $this->voter('mem1'), true);
        $this->c->review($m, $id, 'returned', 'The section was renumbered');
        $this->assertSame('returned', $this->statusOf($id));
        $author = (int) $this->c->proposal($id, $m)['author_id'];
        $this->c->submitProposal($author, $id);
        $rev = $this->c->proposal($id, $m)['revision'];
        $new = $this->c->saveProposal($m, $id, ['summary' => 'Mine', 'revision' => $rev])['revision'];
        $this->refused('Someone else changed', fn () => $this->c->saveProposal($this->pm, $id, ['summary' => 'Theirs', 'revision' => $rev]));
        $this->c->saveProposal($this->pm, $id, ['summary' => 'Both', 'revision' => $new]);
        $this->assertSame('Both', $this->c->proposal($id, $m)['summary']);
    }

    public function testOutsidersCannotProposeAndMembersCannotRunIt(): void
    {
        $k     = $this->kingdom('far');
        $other = $this->player('other', $this->park($k, 'far'), $k);
        $ann   = $this->voter('ann');
        $this->refused('Only members', fn () => $this->c->createProposal($other, 17));
        $this->refused('Only kingdom officers', fn () => $this->c->importDocument($ann, 17, ['label' => 'x', 'text' => 'y']));
        $id = $this->draft($ann, 'Mine', [$this->amend('I.1.1', 'Voting members must be paid up.')]);
        $this->refused('not found', fn () => $this->c->saveProposal($other, $id, ['title' => 'Theirs']));
        $this->c->submitProposal($ann, $id);
        $this->refused('cannot do that', fn () => $this->c->saveProposal($ann, $id, ['title' => 'Changed after submitting']));
    }

    public function testMarkdownFollowsTheAgendaFormat(): void
    {
        $id = $this->draft($this->voter('author'), 'Require the rolls', [$this->amend('II.1.1', 'The Prime Minister shall keep the rolls.')]);
        $p  = $this->c->proposal($id, (int) end($this->fx['mundane']));
        $md = Corpora::asMarkdown($p);
        $this->assertStringContainsString('"The Prime Minister may keep the rolls."', $md);
        $this->assertStringContainsString('The Prime Minister **shall** keep the rolls.', $md);
        $this->assertStringContainsString('- **Rationale:** Because', $md);
    }

    public function testRestoringAnEarlierVersionPutsPassedChangesBackOnTheList(): void
    {
        $p = $this->forwarded('Seven times', [$this->amend('I.1.2', 'Voting members should attend seven times.')]);
        $this->agenda(['item_type' => 'corpora', 'proposal_id' => $p]);
        $this->c->setVoteStatus($p, 'passed');
        $v2 = $this->c->integrate($this->pm, 17, [$p], 'v2', $this->c->tracked(17)['document']['revision'], true);
        $this->assertSame([], $this->c->awaitingIncorporation(17));
        $this->assertSame([$p => 'Seven times'], $this->c->dropped($this->c->document($this->doc)));
        $this->refused('does not have what passed in: Seven times', fn () => $this->c->makeCurrent($this->pm, $this->doc));
        $this->c->makeCurrent($this->pm, $this->doc, true);
        $this->assertSame([$p], array_map('intval', array_column($this->c->awaitingIncorporation(17), 'proposal_id')));
        $this->c->makeCurrent($this->pm, $v2);
        $this->assertSame([], $this->c->awaitingIncorporation(17), 'the version that has it takes it off again');
    }

    public function testAFailedPublishLeavesPassedProposalsWaiting(): void
    {
        $p = $this->forwarded('Broken', [$this->amend('I.1.3', 'See IX.9.9 for how events count.')]);
        $this->agenda(['item_type' => 'corpora', 'proposal_id' => $p]);
        $this->c->setVoteStatus($p, 'passed');
        $c = new class () extends Corpora {
            protected function insert(string $table, array $cols): int
            {
                if ($table === 'corpora_change') {
                    throw new RuntimeException('disk full');
                }
                return parent::insert($table, $cols);
            }
        };
        try {
            $c->integrate($this->pm, 17, [$p], 'v2', $this->c->tracked(17)['document']['revision'], true);
            $this->fail('expected the write to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }
        $this->assertCount(1, $this->c->awaitingIncorporation(17));
    }

    public function testACommitteeMemberWhoMovedAwayCannotAct(): void
    {
        $m = $this->voter('mover');
        $this->c->setCommitteeMember($this->pm, 17, $m, true);
        $this->assertTrue($this->c->onCommittee($m, 17));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET kingdom_id = 1 WHERE mundane_id = $m");
        $this->assertFalse((new Corpora())->onCommittee($m, 17));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET kingdom_id = 17, suspended = 1 WHERE mundane_id = $m");
        $this->assertFalse((new Corpora())->onCommittee($m, 17));
        $this->assertSame([false], array_column((new Corpora())->committee(17), 'sits'), 'still listed, to be removed');
    }

    public function testALongTableIsKeptWhole(): void
    {
        $table = "| Award | For |\n|---|---|\n" . str_repeat("| Griffon | Courage |\n", 1500);
        $id    = $this->c->importDocument($this->pm, 17, ['label' => 'big', 'text' => self::CORPORA . "\n\n" . $table])['document_id'];
        $doc   = $this->c->document($id);
        $was   = end($doc['nodes'])['text'];
        $this->assertGreaterThan(20000, strlen($was));
        $this->c->saveOutline($this->pm, $id, $doc['revision'], $doc['nodes']);
        $after = $this->c->document($id)['nodes'];
        $this->assertSame($was, end($after)['text']);
        $nodes            = $doc['nodes'];
        $nodes[2]['text'] = str_repeat('x', 200001);
        $this->refused('I.1.1 is too long', fn () => $this->c->saveOutline($this->pm, $id, $this->c->document($id)['revision'], $nodes));
    }
}

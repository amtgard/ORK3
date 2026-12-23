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

    private function original(string $cite): string
    {
        $n = $this->c->document($this->doc)['nodes'];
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

        $next  = $this->c->draftNextVersion($this->pm, 17, 'v2');
        $nodes = $this->c->document($next['document_id'])['nodes'];
        $this->assertSame(-1, CorporaOutline::indexOf($nodes, 'I.1.2.b'));
        $this->assertSame([], $this->c->awaitingIncorporation(17));
        $this->c->deleteDraftDocument($this->pm, $next['document_id']);
        $this->assertCount(1, $this->c->awaitingIncorporation(17), 'deleting the draft puts them back');
    }

    public function testTwoPassedProposalsForOneProvisionNeedAPerson(): void
    {
        $a = $this->voter('author');
        foreach (['eight', 'ten'] as $n) {
            $id = $this->draft($a, 'Attend ' . $n . ' times', [$this->amend('I.1.2', 'Voting members should attend ' . $n . ' times.')]);
            $this->c->setVoteStatus($id, 'passed');
        }
        $r = $this->c->draftNextVersion($this->pm, 17, 'v2');
        $this->assertSame(['Attend eight times'], $r['included']);
        $this->assertStringContainsString('also changed by', $r['skipped'][0]['why']);
    }

    public function testAStaleQuoteStopsSubmission(): void
    {
        $a  = $this->voter('author');
        $id = $this->draft($a, 'Attend more', [$this->amend('I.1.2', 'Voting members should attend ten times.')]);
        $v2 = $this->c->importDocument($this->pm, 17, ['label' => 'v2', 'text' => str_replace('six times', 'seven times', self::CORPORA)]);
        $this->c->makeCurrent($this->pm, $v2['document_id']);
        $this->refused('has changed since this was drafted', fn () => $this->c->submitProposal($a, $id));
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
}

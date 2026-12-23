<?php

require_once __DIR__ . '/class.BallotStore.php';
require_once __DIR__ . '/class.CorporaOutline.php';

/**
 * A kingdom's corpora and the proposals to change it: published versions, the
 * committee, and each proposal from draft to the vote and into the next version.
 * The text work is CorporaOutline; the vote itself is Ballot.
 *
 * A proposal still being worked on is always read against the current version, so
 * a quote that has gone stale shows up in its checks. Once it is on an Althing it
 * stays with the version it was voted against.
 */
class Corpora extends BallotStore
{
    private const WORKING = ['draft', 'submitted', 'returned', 'finalized'];
    private const PUBLIC  = ['finalized', 'scheduled', 'passed', 'failed'];

    // -- who may do what ---------------------------------------------------------

    public function canPropose(int $uid, int $kingdomId): bool
    {
        $p = $this->player($uid);
        return $p !== null && !$p['suspended'] && ($p['kingdom_id'] === $kingdomId || $this->canRun($uid, $kingdomId));
    }

    /** Keeps the published text and the committee list. */
    public function canRun(int $uid, int $kingdomId): bool
    {
        return $this->hasAuthority($uid, 'kingdom', $kingdomId);
    }

    public function onCommittee(int $uid, int $kingdomId): bool
    {
        return $uid > 0 && $this->row('SELECT mundane_id FROM ' . DB_PREFIX . 'corpora_committee WHERE kingdom_id = :k AND mundane_id = :m', ['k' => $kingdomId, 'm' => $uid]) !== null;
    }

    private function mayReview(int $uid, int $kingdomId): bool
    {
        return $this->onCommittee($uid, $kingdomId) || $this->canRun($uid, $kingdomId);
    }

    private function requireRun(int $uid, int $kingdomId): void
    {
        if (!$this->canRun($uid, $kingdomId)) {
            throw BallotRefusal::notAllowed('Only kingdom officers can do that.');
        }
    }

    // -- published versions --------------------------------------------------------

    /** @return list<array<string, mixed>> newest first, without the text */
    public function documents(int $kingdomId): array
    {
        return $this->rows('SELECT document_id, kingdom_id, label, effective_on, source_url, status, created_at
                            FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k ORDER BY FIELD(status, \'draft\', \'current\', \'retired\'), document_id DESC', ['k' => $kingdomId]);
    }

    /** @return array<string, mixed>|null row plus 'nodes' */
    public function document(int $documentId): ?array
    {
        $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_document WHERE document_id = :id', ['id' => $documentId]);
        return $r === null ? null : $this->withNodes($r);
    }

    /** @return array<string, mixed>|null */
    public function currentDocument(int $kingdomId): ?array
    {
        $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k AND status = \'current\' ORDER BY document_id DESC LIMIT 1', ['k' => $kingdomId]);
        return $r === null ? null : $this->withNodes($r);
    }

    private function withNodes(array $r): array
    {
        $r['nodes'] = json_decode((string) $r['nodes_json'], true) ?: [];
        unset($r['nodes_json']);
        return $r;
    }

    /** @return array{document_id: int, provisions: int, warnings: list<string>} */
    public function importDocument(int $uid, int $kingdomId, array $in): array
    {
        $this->requireRun($uid, $kingdomId);
        $label = self::clip($in['label'] ?? '', 80);
        if ($label === '') {
            throw new BallotRefusal('Name this version, such as v5.3.');
        }
        $text = (string) ($in['text'] ?? '');
        if (strlen($text) > 3000000) {
            throw new BallotRefusal('That is too long to be one document.');
        }
        $parsed = CorporaOutline::parse($text);
        if (!$parsed['nodes']) {
            throw new BallotRefusal('No articles were found. The text needs headings such as "Article I: Membership" and "Section 1: Voting".');
        }
        $id = $this->saveDocument($uid, $kingdomId, $label, $parsed['nodes'], self::moment($in['effective_on'] ?? ''), self::url($in['source_url'] ?? ''));
        return ['document_id' => $id, 'provisions' => count($parsed['nodes']), 'warnings' => $parsed['warnings']];
    }

    private function saveDocument(int $uid, int $kingdomId, string $label, array $nodes, ?string $on, ?string $url): int
    {
        $json = json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return $this->insert('corpora_document', [
            'kingdom_id' => $kingdomId, 'label' => $label, 'effective_on' => $on === null ? null : substr($on, 0, 10), 'source_url' => $url,
            'status' => 'draft', 'nodes_json' => $json, 'created_by' => $uid, 'created_at' => self::now(),
        ]);
    }

    public function makeCurrent(int $uid, int $documentId): void
    {
        $doc = $this->document($documentId) ?? throw new BallotRefusal('That version was not found.');
        $this->requireRun($uid, (int) $doc['kingdom_id']);
        if ($doc['status'] === 'current') {
            return;
        }
        $this->atomically(function () use ($doc, $documentId) {
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_document SET status = \'retired\' WHERE kingdom_id = :k AND status = \'current\'', ['k' => $doc['kingdom_id']]);
            $this->patch('corpora_document', 'document_id', $documentId, ['status' => 'current']);
        });
        Ork3::$Lib->dangeraudit->audit(__METHOD__, ['by_whom_id' => $uid, 'DocumentId' => $documentId], 'Kingdom', (int) $doc['kingdom_id'], null, ['label' => $doc['label']]);
    }

    public function deleteDraftDocument(int $uid, int $documentId): void
    {
        $doc = $this->document($documentId) ?? throw new BallotRefusal('That version was not found.');
        $this->requireRun($uid, (int) $doc['kingdom_id']);
        if ($doc['status'] !== 'draft') {
            throw new BallotRefusal('Only a draft version can be deleted.');
        }
        $this->atomically(function () use ($documentId) {
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET incorporated_in = NULL WHERE incorporated_in = :d', ['d' => $documentId]);
            $this->run('DELETE FROM ' . DB_PREFIX . 'corpora_document WHERE document_id = :d', ['d' => $documentId]);
        });
    }

    /** Passed proposals not yet written into a version. */
    public function awaitingIncorporation(int $kingdomId): array
    {
        return $this->rows('SELECT proposal_id, title, document_id, changes_json FROM ' . DB_PREFIX . 'corpora_proposal
                            WHERE kingdom_id = :k AND status = \'passed\' AND incorporated_in IS NULL ORDER BY proposal_id', ['k' => $kingdomId]);
    }

    /**
     * Writes every passed proposal into a new draft version. One whose quoted text
     * no longer matches, or that touches a provision another already changed, is
     * left out and named, for a person to settle.
     *
     * @return array{document_id: int, included: list<string>, skipped: list<array{title: string, why: string}>, moved: int}
     */
    public function draftNextVersion(int $uid, int $kingdomId, string $label): array
    {
        $this->requireRun($uid, $kingdomId);
        $current = $this->currentDocument($kingdomId) ?? throw new BallotRefusal('There is no current version to build on.');
        $label   = self::clip($label, 80);
        if ($label === '') {
            throw new BallotRefusal('Name the new version, such as v5.4.');
        }
        $all = $ids = $included = $skipped = $touched = [];
        foreach ($this->awaitingIncorporation($kingdomId) as $p) {
            $changes = json_decode((string) $p['changes_json'], true) ?: [];
            $why     = '';
            foreach ($changes as $c) {
                $i = CorporaOutline::indexOf($current['nodes'], (string) $c['cite']);
                if ($i < 0) {
                    $why = $c['cite'] . ' is not in ' . $current['label'] . '.';
                } elseif (CorporaOutline::cleanInput((string) ($c['original'] ?? '')) !== CorporaOutline::cleanInput($current['nodes'][$i]['text'])) {
                    $why = $c['cite'] . ' no longer reads as it did when this was voted on.';
                } elseif (in_array($c['op'], ['amend', 'strike'], true) && isset($touched[$c['cite']])) {
                    $why = $c['cite'] . ' is also changed by "' . $touched[$c['cite']] . '".';
                }
                if ($why !== '') {
                    break;
                }
            }
            if ($why === '') {
                $errors = CorporaOutline::apply($current['nodes'], array_merge($all, $changes))['errors'];
                $why    = $errors[0] ?? '';
            }
            if ($why !== '') {
                $skipped[] = ['title' => $p['title'], 'why' => $why];
                continue;
            }
            foreach ($changes as $c) {
                if (in_array($c['op'], ['amend', 'strike'], true)) {
                    $touched[$c['cite']] = $p['title'];
                }
            }
            $all        = array_merge($all, $changes);
            $ids[]      = (int) $p['proposal_id'];
            $included[] = $p['title'];
        }
        if (!$ids) {
            throw new BallotRefusal($skipped ? 'None of the passed proposals could be written in: ' . $skipped[0]['why'] : 'No passed proposals are waiting.');
        }
        $applied = CorporaOutline::apply($current['nodes'], $all);
        $nodes   = array_map(function ($n) {
            unset($n['change']);
            return $n;
        }, $applied['nodes']);
        $id = $this->atomically(function () use ($uid, $kingdomId, $label, $nodes, $ids) {
            $id = $this->saveDocument($uid, $kingdomId, $label, $nodes, null, null);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET incorporated_in = :d WHERE proposal_id IN (' . implode(',', $ids) . ')', ['d' => $id]);
            return $id;
        });
        return ['document_id' => $id, 'included' => $included, 'skipped' => $skipped, 'moved' => count($applied['moved'])];
    }

    // -- committee -------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function committee(int $kingdomId): array
    {
        $rows  = $this->rows('SELECT mundane_id, is_chair FROM ' . DB_PREFIX . 'corpora_committee WHERE kingdom_id = :k', ['k' => $kingdomId]);
        $names = $this->players(array_column($rows, 'mundane_id'));
        $out   = [];
        foreach ($rows as $r) {
            $id    = (int) $r['mundane_id'];
            $out[] = ['mundane_id' => $id, 'persona' => $names[$id]['persona'] ?? 'Former player', 'park' => $names[$id]['park'] ?? '', 'is_chair' => (bool) $r['is_chair']];
        }
        usort($out, fn ($a, $b) => [$b['is_chair'], strtolower($a['persona'])] <=> [$a['is_chair'], strtolower($b['persona'])]);
        return $out;
    }

    public function setCommitteeMember(int $uid, int $kingdomId, int $mundaneId, bool $member, bool $chair = false): void
    {
        $this->requireRun($uid, $kingdomId);
        $p = $this->player($mundaneId) ?? throw new BallotRefusal('Choose a player.');
        $this->atomically(function () use ($uid, $kingdomId, $mundaneId, $member, $chair, $p) {
            $key = ['k' => $kingdomId, 'm' => $mundaneId];
            if ($member && $p['kingdom_id'] !== $kingdomId) {
                throw new BallotRefusal($p['persona'] . ' plays in another kingdom.');
            }
            if ($member && $chair) {
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_committee SET is_chair = 0 WHERE kingdom_id = :k', ['k' => $kingdomId]);
            }
            $this->run('DELETE FROM ' . DB_PREFIX . 'corpora_committee WHERE kingdom_id = :k AND mundane_id = :m', $key);
            if ($member) {
                $this->insert('corpora_committee', ['kingdom_id' => $kingdomId, 'mundane_id' => $mundaneId, 'is_chair' => (int) $chair, 'added_by' => $uid, 'added_at' => self::now()]);
            }
        });
    }

    // -- proposals ---------------------------------------------------------------------

    public function createProposal(int $uid, int $kingdomId): int
    {
        if (!$this->canPropose($uid, $kingdomId)) {
            throw BallotRefusal::notAllowed('Only members of this kingdom can propose changes to its corpora.');
        }
        $doc = $this->currentDocument($kingdomId) ?? throw new BallotRefusal('A kingdom officer needs to add the corpora first.');
        $now = self::now();
        return $this->insert('corpora_proposal', [
            'kingdom_id' => $kingdomId, 'document_id' => $doc['document_id'], 'author_id' => $uid, 'changes_json' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * One proposal as $uid may see it, or null. Adds the document it is read
     * against, its changes described, its checks, reviews, and what $uid may do.
     *
     * @return array<string, mixed>|null
     */
    public function proposal(int $proposalId, int $uid): ?array
    {
        $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :id', ['id' => $proposalId]);
        if ($r === null) {
            return null;
        }
        $kid      = (int) $r['kingdom_id'];
        $author   = $uid > 0 && (int) $r['author_id'] === $uid;
        $reviewer = $this->mayReview($uid, $kid);
        $status   = (string) $r['status'];
        if (!in_array($status, self::PUBLIC, true) && !$author && !($reviewer && $status !== 'draft')) {
            return null;
        }
        $working       = in_array($status, self::WORKING, true);
        $doc           = ($working ? $this->currentDocument($kid) : null) ?? $this->document((int) $r['document_id']);
        $r['changes']  = json_decode((string) $r['changes_json'], true) ?: [];
        $r['author']   = $this->persona((int) $r['author_id']);
        $r['document'] = $doc;
        $r['described'] = CorporaOutline::describe($doc['nodes'] ?? [], $r['changes']);
        $r['checks']   = $working ? CorporaOutline::check($doc['nodes'] ?? [], $r['changes'], $r) : [];
        unset($r['changes_json']);

        $committee      = $this->committee($kid);
        $onCommittee    = in_array($uid, array_column($committee, 'mundane_id'), true);
        $r['reviews']   = $author || $reviewer ? $this->reviews($proposalId) : [];
        $r['tally']     = $this->reviewTally($r['reviews'], $committee);
        $clean          = !array_filter($r['checks'], fn ($c) => $c['level'] === 'block');
        $r['may']       = [
            'edit'     => ($author && in_array($status, ['draft', 'returned'], true)) || ($reviewer && $status === 'submitted'),
            'submit'   => $author && in_array($status, ['draft', 'returned'], true),
            'withdraw' => $author && in_array($status, ['draft', 'returned', 'submitted', 'finalized'], true),
            'review'   => $reviewer && $status === 'submitted',
            'vote'     => $onCommittee && $status === 'submitted',
            'finalize' => $reviewer && $status === 'submitted' && $clean && ($r['tally']['size'] === 0 || $r['tally']['forward'] >= $r['tally']['needed']),
        ];
        return $r;
    }

    private function reviews(int $proposalId): array
    {
        $rows  = $this->rows('SELECT review_id, mundane_id, verdict, comment, live, created_at FROM ' . DB_PREFIX . 'corpora_review WHERE proposal_id = :p ORDER BY review_id', ['p' => $proposalId]);
        $names = $this->players(array_column($rows, 'mundane_id'));
        foreach ($rows as &$r) {
            $r['persona'] = $names[(int) $r['mundane_id']]['persona'] ?? 'Former player';
        }
        return $rows;
    }

    /** Each member's latest live vote; a majority of the whole committee forwards it. */
    private function reviewTally(array $reviews, array $committee): array
    {
        $members = array_column($committee, 'mundane_id');
        $votes   = [];
        foreach ($reviews as $r) {
            if ($r['live'] && in_array($r['verdict'], ['forward', 'against'], true) && in_array((int) $r['mundane_id'], $members, true)) {
                $votes[(int) $r['mundane_id']] = $r['verdict'];
            }
        }
        $n = array_count_values($votes);
        return ['size' => count($members), 'forward' => $n['forward'] ?? 0, 'against' => $n['against'] ?? 0, 'needed' => intdiv(count($members), 2) + 1];
    }

    private function requireProposal(int $proposalId, int $uid, string $may): array
    {
        $p = $this->proposal($proposalId, $uid) ?? throw new BallotRefusal('That proposal was not found.');
        if (!$p['may'][$may]) {
            throw BallotRefusal::notAllowed('You cannot do that while the proposal is ' . $p['status'] . '.');
        }
        return $p;
    }

    public function saveProposal(int $uid, int $proposalId, array $in): array
    {
        $p   = $this->requireProposal($proposalId, $uid, 'edit');
        $doc = $p['document'];
        $set = ['updated_at' => self::now()];
        foreach (['title' => 200, 'summary' => 4000, 'rationale' => 6000, 'impact_note' => 300, 'note' => 4000] as $f => $max) {
            if (array_key_exists($f, $in)) {
                $set[$f] = self::clip($in[$f], $max);
            }
        }
        if (array_key_exists('impact', $in)) {
            $set['impact'] = in_array($in['impact'], ['low', 'medium', 'high'], true) ? $in['impact'] : null;
        }
        if (array_key_exists('changes', $in)) {
            $set['changes_json'] = json_encode($this->cleanChanges((array) $in['changes']), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $set['document_id']  = $doc['document_id'];
        }
        $this->atomically(function () use ($proposalId, $set, $p) {
            $this->patch('corpora_proposal', 'proposal_id', $proposalId, $set);
            if ($p['status'] === 'submitted') {
                // The committee voted on wording that has now changed.
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_review SET live = 0 WHERE proposal_id = :p AND verdict IN (\'forward\', \'against\')', ['p' => $proposalId]);
            }
        });
        return $this->proposal($proposalId, $uid);
    }

    private function cleanChanges(array $changes): array
    {
        $out = [];
        foreach (array_slice($changes, 0, 60) as $c) {
            if (!is_array($c) || !in_array($c['op'] ?? '', CorporaOutline::OPS, true)) {
                continue;
            }
            $out[] = [
                'op' => $c['op'], 'cite' => self::clip($c['cite'] ?? '', 80), 'original' => self::clip($c['original'] ?? '', 20000),
                'text' => $c['op'] === 'strike' ? '' : CorporaOutline::cleanInput(self::clip($c['text'] ?? '', 20000)),
            ];
        }
        return $out;
    }

    /** Checks and wording for changes still being typed; saves nothing. */
    public function preview(int $kingdomId, array $in): array
    {
        $doc     = $this->currentDocument($kingdomId) ?? throw new BallotRefusal('This kingdom has no corpora on file.');
        $changes = $this->cleanChanges((array) ($in['changes'] ?? []));
        return ['described' => CorporaOutline::describe($doc['nodes'], $changes), 'checks' => CorporaOutline::check($doc['nodes'], $changes, $in)];
    }

    public function submitProposal(int $uid, int $proposalId): void
    {
        $p = $this->requireProposal($proposalId, $uid, 'submit');
        foreach ($p['checks'] as $c) {
            if ($c['level'] === 'block') {
                throw new BallotRefusal($c['text']);
            }
        }
        $now = self::now();
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now]);
        foreach ($this->committee((int) $p['kingdom_id']) as $m) {
            if ($m['mundane_id'] !== $uid) {
                $this->notify($m['mundane_id'], 'corpora', 'Corpora proposal to review: ' . $p['title'], 'Ballot/proposal/' . $proposalId);
            }
        }
    }

    public function withdrawProposal(int $uid, int $proposalId): void
    {
        $p = $this->requireProposal($proposalId, $uid, 'withdraw');
        if ($p['status'] === 'draft') {
            $this->run('DELETE FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p', ['p' => $proposalId]);
            return;
        }
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => 'withdrawn', 'updated_at' => self::now()]);
    }

    /** forward | against (committee members), comment | returned | finalized. */
    public function review(int $uid, int $proposalId, string $verdict, string $comment): void
    {
        $need = ['forward' => 'vote', 'against' => 'vote', 'comment' => 'review', 'returned' => 'review', 'finalized' => 'finalize'][$verdict] ?? throw new BallotRefusal('Choose a response.');
        $p    = $this->requireProposal($proposalId, $uid, 'review');
        if (!$p['may'][$need]) {
            throw $need === 'vote'
                ? BallotRefusal::notAllowed('Only committee members vote on forwarding a proposal.')
                : new BallotRefusal('It needs ' . $p['tally']['needed'] . ' committee votes to forward and no unresolved problems.');
        }
        $comment = self::clip($comment, 4000);
        if ($comment === '' && in_array($verdict, ['comment', 'returned'], true)) {
            throw new BallotRefusal($verdict === 'returned' ? 'Tell the author what to change.' : 'Write a comment.');
        }
        $this->atomically(function () use ($uid, $proposalId, $verdict, $comment, $p) {
            $this->insert('corpora_review', ['proposal_id' => $proposalId, 'mundane_id' => $uid, 'verdict' => $verdict, 'comment' => $comment === '' ? null : $comment, 'created_at' => self::now()]);
            if (in_array($verdict, ['returned', 'finalized'], true)) {
                $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => $verdict, 'updated_at' => self::now()]);
            }
            if ($verdict === 'returned') {
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_review SET live = 0 WHERE proposal_id = :p', ['p' => $proposalId]);
            }
        });
        if ($uid !== (int) $p['author_id'] && $verdict !== 'against' && $verdict !== 'forward') {
            $said = ['comment' => 'New comment on', 'returned' => 'Changes requested on', 'finalized' => 'Ready for the Althing:'][$verdict];
            $this->notify((int) $p['author_id'], 'corpora', $said . ' ' . $p['title'], 'Ballot/proposal/' . $proposalId);
        }
    }

    /** @return list<array<string, mixed>> what $uid may see, newest first */
    public function proposals(int $kingdomId, int $uid): array
    {
        $reviewer = $this->mayReview($uid, $kingdomId);
        $public   = '\'' . implode('\',\'', self::PUBLIC) . '\'';
        $see      = 'status IN (' . $public . ') OR author_id = :u' . ($reviewer ? ' OR status <> \'draft\'' : '');
        $rows     = $this->rows('SELECT proposal_id, author_id, title, summary, impact, status, changes_json, incorporated_in, updated_at
                                 FROM ' . DB_PREFIX . 'corpora_proposal WHERE kingdom_id = :k AND (' . $see . ') ORDER BY updated_at DESC, proposal_id DESC LIMIT 300', ['k' => $kingdomId, 'u' => $uid]);
        $names    = $this->players(array_column($rows, 'author_id'));
        foreach ($rows as &$r) {
            $r['author'] = $names[(int) $r['author_id']]['persona'] ?? 'Former player';
            $r['cites']  = array_values(array_unique(array_column(json_decode((string) $r['changes_json'], true) ?: [], 'cite')));
            unset($r['changes_json']);
        }
        return $rows;
    }

    // -- for Ballot ---------------------------------------------------------------------

    /** Exactly what voters will read, fixed when the proposal goes on an agenda. */
    public function snapshot(int $kingdomId, int $proposalId): array
    {
        $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p AND kingdom_id = :k', ['p' => $proposalId, 'k' => $kingdomId])
            ?? throw new BallotRefusal('That proposal was not found.');
        if ($r['status'] !== 'finalized') {
            throw new BallotRefusal('Only a proposal the committee has forwarded can go on an agenda.');
        }
        $doc     = $this->currentDocument($kingdomId) ?? throw new BallotRefusal('This kingdom has no corpora on file.');
        $changes = json_decode((string) $r['changes_json'], true) ?: [];
        foreach (CorporaOutline::check($doc['nodes'], $changes, $r) as $c) {
            if ($c['level'] === 'block') {
                throw new BallotRefusal($c['text']);
            }
        }
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['document_id' => $doc['document_id']]);
        return [
            'title' => $r['title'], 'summary' => $r['summary'], 'rationale' => $r['rationale'], 'impact' => $r['impact'], 'impact_note' => $r['impact_note'],
            'note' => $r['note'], 'author' => $this->persona((int) $r['author_id']), 'version' => $doc['label'], 'described' => CorporaOutline::describe($doc['nodes'], $changes),
        ];
    }

    /** scheduled when it goes on an agenda, finalized if taken off, passed or failed when certified. */
    public function setVoteStatus(int $proposalId, string $status): void
    {
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => $status, 'updated_at' => self::now()]);
    }

    /** The proposal in the Althing agenda's format, to paste elsewhere. */
    public static function asMarkdown(array $p): string
    {
        $lines = ['### ' . $p['title'], ''];
        if (trim((string) ($p['summary'] ?? '')) !== '') {
            $lines[] = '- **Summary:** ' . trim($p['summary']);
        }
        $current = $change = [];
        foreach ($p['described'] as $d) {
            if ($d['current'] !== '' && in_array($d['op'], ['amend', 'strike'], true)) {
                $current[] = '    - ' . $d['spelled'] . ': "' . $d['current'] . '"';
                foreach ($d['children'] as $c) {
                    $current[] = str_repeat('    ', 1 + $c['depth']) . '- ' . $c['marker'] . '. ' . $c['text'];
                }
            }
            $change[] = '    - ' . $d['instruction'];
            if ($d['op'] === 'amend') {
                $bold = '';
                foreach ($d['diff'] as $run) {
                    $bold .= $run['t'] === '-' ? '' : ($run['t'] === '+' ? preg_replace('/^(\s*)(.*?)(\s*)$/su', '$1**$2**$3', $run['s']) : $run['s']);
                }
                $change[] = '        - ' . trim($bold);
            } elseif ($d['op'] !== 'strike') {
                $change[] = '        - ' . $d['text'];
            }
        }
        $lines[] = '- **Current State:**' . ($current ? '' : ' No provision covers this today.');
        $lines   = array_merge($lines, $current, ['- **Proposed Change:**'], $change);
        $lines[] = '- **Rationale:** ' . trim((string) $p['rationale']);
        $lines[] = '- **Impact:** ' . ucfirst((string) $p['impact']) . (trim((string) ($p['impact_note'] ?? '')) !== '' ? '. ' . trim($p['impact_note']) : '');
        if (trim((string) ($p['note'] ?? '')) !== '') {
            $lines[] = '- **Note:** ' . trim($p['note']);
        }
        return implode("\n", $lines) . "\n";
    }
}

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
    private const LONGEST = 200000; // characters in one provision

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
        return $uid > 0 && in_array($uid, array_column($this->sitting($kingdomId), 'mundane_id'), true);
    }

    /** Committee members who may act: one who moved to another kingdom or is suspended may not. */
    private function sitting(int $kingdomId): array
    {
        return array_values(array_filter($this->committee($kingdomId), fn ($m) => $m['sits']));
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
        $r['nodes']    = json_decode((string) $r['nodes_json'], true) ?: [];
        $r['revision'] = md5((string) $r['nodes_json']);
        unset($r['nodes_json']);
        return $r;
    }

    /** A version as a finished PDF. The caller decides who may read it. */
    public function pdf(array $doc, string $kingdom): string
    {
        require_once DIR_LIB . 'CorporaPdf.php';
        $notes = [];
        if ($doc['status'] === 'draft') {
            $notes[] = 'Draft. Not in effect.';
        } elseif ($doc['status'] === 'retired') {
            $now     = $this->currentDocument((int) $doc['kingdom_id']);
            $notes[] = 'An earlier version' . ($now ? '. The current one is ' . $now['label'] . '.' : '.');
        }
        if ($doc['effective_on']) {
            $notes[] = 'In effect from ' . date('F j, Y', strtotime($doc['effective_on']));
        }
        $notes[] = 'As of ' . date('F j, Y', strtotime(self::now()));
        $crest   = $this->crest((int) $doc['kingdom_id']);
        try {
            return CorporaPdf::render($doc['nodes'], ['kingdom' => $kingdom, 'label' => $doc['label'], 'notes' => $notes, 'draft' => $doc['status'] === 'draft', 'crest' => $crest]);
        } finally {
            if ($crest !== null) {
                unlink($crest);
            }
        }
    }

    /** The kingdom's heraldry as a small JPEG on white, in a temporary file. Null if there is none that can be read. */
    private function crest(int $kingdomId): ?string
    {
        foreach (['.png', '.jpg'] as $ext) {
            $from = DIR_KINGDOM_HERALDRY . sprintf('%04d', $kingdomId) . $ext;
            if (!function_exists('imagecreatefromstring') || !is_file($from)) {
                continue;
            }
            $size = @getimagesize($from);
            if (!$size || $size[0] * $size[1] > 16000000 || !($image = @imagecreatefromstring((string) file_get_contents($from)))) {
                return null;
            }
            $k      = min(1, 700 / max($size[0], $size[1]));
            $w      = max(1, (int) round($size[0] * $k));
            $h      = max(1, (int) round($size[1] * $k));
            $canvas = imagecreatetruecolor($w, $h);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
            $to = tempnam(sys_get_temp_dir(), 'corpora');
            if ($to !== false && imagejpeg($canvas, $to, 88)) {
                return $to;
            }
            return null;
        }
        return null;
    }

    /**
     * Makes a draft from pasted text, or from blocks: the outline, as JSON, that
     * corpora-file.js read out of a Word file or PDF in the officer's browser.
     *
     * @return array{document_id: int, provisions: int, warnings: list<string>}
     */
    public function importDocument(int $uid, int $kingdomId, array $in): array
    {
        $this->requireRun($uid, $kingdomId);
        $label = self::clip($in['label'] ?? '', 80);
        if ($label === '') {
            throw new BallotRefusal('Name this version, such as v5.3.');
        }
        $text   = is_scalar($in['text'] ?? '') ? trim((string) ($in['text'] ?? '')) : '';
        $blocks = is_scalar($in['blocks'] ?? '') ? (string) ($in['blocks'] ?? '') : '';
        if (max(strlen($text), strlen($blocks)) > 3000000) {
            throw new BallotRefusal('That is too long to be one document.');
        }
        if ($blocks !== '') {
            $blocks = json_decode($blocks, true);
            if (!is_array($blocks) || !in_array('article', array_column($blocks, 'kind'), true)) {
                throw new BallotRefusal('That file could not be read. Choose it again, or paste the text.');
            }
            $parsed = ['nodes' => self::blocks($blocks), 'warnings' => []]; // the page has shown what to look at
        } elseif ($text === '') {
            throw new BallotRefusal('Choose a Word file or PDF, or paste the text.');
        } else {
            $parsed = CorporaOutline::parse($text);
        }
        if (!$parsed['nodes']) {
            throw new BallotRefusal('No articles were found. The text needs headings such as "Article I: Membership" and "Section 1: Voting".');
        }
        $id = $this->saveDocument($uid, $kingdomId, $label, $parsed['nodes'], self::moment($in['effective_on'] ?? ''), self::url($in['source_url'] ?? ''));
        return ['document_id' => $id, 'provisions' => count($parsed['nodes']), 'warnings' => $parsed['warnings']];
    }

    /** A new draft: a copy of $from to work on, or an empty first article. */
    public function startDraft(int $uid, int $kingdomId, string $label, int $from = 0): int
    {
        $this->requireRun($uid, $kingdomId);
        $label = self::clip($label, 80);
        if ($label === '') {
            throw new BallotRefusal('Name the new version, such as v5.4.');
        }
        $nodes = CorporaOutline::number([['kind' => 'article'], ['kind' => 'section'], ['kind' => 'item', 'depth' => 2]]);
        $url   = $base = null;
        if ($from > 0) {
            $doc = $this->document($from);
            if ($doc === null || (int) $doc['kingdom_id'] !== $kingdomId) {
                throw new BallotRefusal('That version was not found.');
            }
            $nodes = $doc['nodes'];
            $url   = $doc['source_url'];
            $base  = $doc['status'] === 'draft' ? ($doc['based_on'] === null ? null : (int) $doc['based_on']) : $from; // what the text really came from
        }
        return $this->saveDocument($uid, $kingdomId, $label, $nodes, null, $url, $base);
    }

    private static function encode(array $nodes): string
    {
        return json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function saveDocument(int $uid, int $kingdomId, string $label, array $nodes, ?string $on, ?string $url, ?int $basedOn = null): int
    {
        $basedOn ??= (int) ($this->row('SELECT document_id FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k AND status = \'current\'', ['k' => $kingdomId])['document_id'] ?? 0);
        return $this->insert('corpora_document', [
            'kingdom_id' => $kingdomId, 'label' => $label, 'effective_on' => $on === null ? null : substr($on, 0, 10), 'source_url' => $url,
            'based_on' => $basedOn,
            'status' => 'draft', 'nodes_json' => self::encode($nodes), 'created_by' => $uid, 'created_at' => self::now(),
        ]);
    }

    private function requireDraft(int $uid, int $documentId): array
    {
        $doc = $this->document($documentId) ?? throw new BallotRefusal('That version was not found.');
        $this->requireRun($uid, (int) $doc['kingdom_id']);
        if ($doc['status'] !== 'draft') {
            throw new BallotRefusal('Only a draft can be edited. Start a new draft from this version.');
        }
        return $doc;
    }

    /** What a browser sent as an outline, checked and numbered. */
    private static function blocks(array $blocks): array
    {
        if (!$blocks || count($blocks) > 6000) {
            throw new BallotRefusal($blocks ? 'That is too long to be one document.' : 'A document needs at least one article.');
        }
        foreach ($blocks as &$b) {
            $b = is_array($b) ? $b : [];
            foreach (['text' => PHP_INT_MAX, 'label' => 80, 'was' => 90] as $f => $max) {
                $b[$f] = is_scalar($b[$f] ?? '') ? self::clip((string) ($b[$f] ?? ''), $max) : '';
            }
        }
        unset($b);
        $nodes = CorporaOutline::number($blocks);
        foreach ($nodes as $n) {
            self::whole($n['text'], $n['cite']);
        }
        return $nodes;
    }

    /**
     * Saves the editor's outline over a draft. Refuses (code 9) if the draft changed
     * since $revision, unless $force. $follow also rewrites references to provisions
     * that were renumbered, except in the provisions (by index) in $keep, whose
     * references an officer says are already right.
     *
     * @return array{revision: string, problems: list<array<string, mixed>>, texts: array<int, string>} texts: index => rewritten words
     */
    public function saveOutline(int $uid, int $documentId, string $revision, array $blocks, bool $force = false, bool $follow = false, array $keep = []): array
    {
        $nodes = self::blocks($blocks);
        $texts = [];
        if ($follow) {
            $r     = CorporaOutline::followMoves($nodes, CorporaOutline::renumbered($nodes), $keep);
            $nodes = $r['nodes'];
            foreach ($r['changed'] as $i) {
                $texts[$i] = $nodes[$i]['text'];
            }
            foreach ($nodes as &$n) {
                unset($n['was']);
            }
            unset($n);
        }
        $json = self::encode($nodes);
        if (strlen($json) > 8000000) {
            throw new BallotRefusal('That is too long to be one document.');
        }
        $saved = $this->holding('corpora_document', 'document_id', $documentId, function () use ($uid, $documentId, $revision, $force, $json) {
            $doc = $this->requireDraft($uid, $documentId);
            if (!$force && !hash_equals($doc['revision'], $revision)) {
                throw new BallotRefusal('Someone else changed this draft since you opened it.', 9);
            }
            $this->patch('corpora_document', 'document_id', $documentId, ['nodes_json' => $json]);
            return $this->document($documentId)['revision']; // of what was stored
        });
        return ['revision' => $saved, 'problems' => CorporaOutline::problems($nodes), 'texts' => $texts];
    }

    public function saveDetails(int $uid, int $documentId, array $in): void
    {
        $this->holding('corpora_document', 'document_id', $documentId, function () use ($uid, $documentId, $in) {
            $this->requireDraft($uid, $documentId);
            $label = self::clip($in['label'] ?? '', 80);
            if ($label === '') {
                throw new BallotRefusal('Name this version, such as v5.4.');
            }
            $on = self::moment($in['effective_on'] ?? '');
            $this->patch('corpora_document', 'document_id', $documentId, ['label' => $label, 'effective_on' => $on === null ? null : substr($on, 0, 10), 'source_url' => self::url($in['source_url'] ?? '')]);
        });
    }

    /** Pasted text as provisions for the editor to place. */
    public function readPasted(int $uid, int $kingdomId, string $text): array
    {
        $this->requireRun($uid, $kingdomId);
        if (strlen($text) > 3000000) {
            throw new BallotRefusal('That is too much to paste at once.');
        }
        return CorporaOutline::fragment($text);
    }

    /** The current version, when a draft was not made from it, so publishing the draft would undo what it changed. Null otherwise. */
    public function overtaken(array $doc): ?array
    {
        $now = $doc['status'] === 'draft' && $doc['based_on'] !== null ? $this->currentDocument((int) $doc['kingdom_id']) : null;
        return $now !== null && (int) $now['document_id'] !== (int) $doc['based_on'] ? $now : null;
    }

    /** The version and those it was built on, newest first. @return list<int> */
    private function lineage(array $doc): array
    {
        $based = array_column($this->rows('SELECT document_id, based_on FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k', ['k' => $doc['kingdom_id']]), 'based_on', 'document_id');
        $out   = [];
        for ($id = (int) $doc['document_id']; $id > 0 && !in_array($id, $out, true); $id = (int) ($based[$id] ?? 0)) {
            $out[] = $id;
        }
        return $out;
    }

    /** Passed proposals that making this version current takes back out of the corpora. @return array<int, string> proposal => title */
    public function dropped(array $doc): array
    {
        if ($doc['status'] === 'current' || ($doc['status'] === 'draft' && $doc['based_on'] === null)) {
            return [];
        }
        $in = implode(',', $this->lineage($doc));
        return array_column($this->rows('SELECT p.proposal_id, p.title FROM ' . DB_PREFIX . 'corpora_proposal p JOIN ' . DB_PREFIX . 'corpora_document d ON d.document_id = p.incorporated_in
                                         WHERE p.kingdom_id = :k AND d.status <> \'draft\' AND p.incorporated_in NOT IN (' . $in . ') AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'corpora_change c
                                         WHERE c.proposal_id = p.proposal_id AND c.kind IN (\'voted\', \'settled\') AND c.document_id IN (' . $in . ')) ORDER BY p.proposal_id', ['k' => $doc['kingdom_id']]), 'title', 'proposal_id');
    }

    /** $replace confirms publishing a draft that was not made from the current version, or dropping passed changes. */
    public function makeCurrent(int $uid, int $documentId, bool $replace = false): void
    {
        $kid = (int) ($this->document($documentId)['kingdom_id'] ?? throw new BallotRefusal('That version was not found.'));
        $this->requireRun($uid, $kid);
        $this->atomically(function () use ($uid, $documentId, $kid, $replace) {
            // Held together, so no edit, deletion or other publishing lands between reading this version and writing it.
            if (!$this->rows('SELECT document_id FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k ORDER BY document_id FOR UPDATE', ['k' => $kid])) {
                throw BallotRefusal::busy();
            }
            $doc = $this->document($documentId) ?? throw new BallotRefusal('That version was not found.');
            if (!$replace && ($now = $this->overtaken($doc))) {
                throw new BallotRefusal('This draft was not made from ' . $now['label'] . ', so publishing it would undo what ' . $now['label'] . ' changed. Reload the page to compare them.');
            }
            if (!$replace && ($out = $this->dropped($doc))) {
                throw new BallotRefusal('This version does not have what passed in: ' . implode(', ', $out) . '. Reload the page to see what making it current does.');
            }
            $this->publish($uid, $doc);
        });
    }

    /** $doc must have been read with its row held. */
    private function publish(int $uid, array $doc): void
    {
        if ($doc['status'] === 'current') {
            return;
        }
        if ($doc['status'] === 'draft') {
            foreach (CorporaOutline::problems($doc['nodes']) as $p) {
                if ($p['level'] === 'block') {
                    throw new BallotRefusal($p['cite'] . ': ' . $p['text']);
                }
                if ($p['level'] === 'moved') {
                    throw new BallotRefusal('References to renumbered provisions still need updating. Open the editor and choose Update references.');
                }
            }
        }
        $kid = (int) $doc['kingdom_id'];
        $id  = (int) $doc['document_id'];
        $this->atomically(function () use ($uid, $doc, $kid, $id) {
            $nodes = array_map(fn ($n) => array_diff_key($n, ['was' => 1]), $doc['nodes']);
            // What passed and is not in this version waits to be written in again; what it already had does not.
            if ($out = $this->dropped($doc)) {
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET incorporated_in = NULL WHERE proposal_id IN (' . implode(',', array_keys($out)) . ')');
            }
            $in = implode(',', $this->lineage($doc));
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal p JOIN ' . DB_PREFIX . 'corpora_change c ON c.proposal_id = p.proposal_id AND c.kind IN (\'voted\', \'settled\') AND c.document_id IN (' . $in . ')
                        SET p.incorporated_in = c.document_id WHERE p.incorporated_in IS NULL AND p.kingdom_id = :k', ['k' => $kid]);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_document SET status = \'retired\' WHERE kingdom_id = :k AND status = \'current\'', ['k' => $kid]);
            $this->patch('corpora_document', 'document_id', $id, ['status' => 'current', 'nodes_json' => self::encode($nodes), 'effective_on' => $doc['effective_on'] ?? substr(self::now(), 0, 10)]);
            $this->record($uid, $kid, $id, 'version', ['note' => $doc['label'] . ($doc['status'] === 'draft' ? ' took effect.' : ' was restored.')]);
            if ($doc['status'] === 'draft') {
                foreach ($this->rows('SELECT proposal_id, title FROM ' . DB_PREFIX . 'corpora_proposal WHERE incorporated_in = :d ORDER BY proposal_id', ['d' => $id]) as $p) {
                    $this->record($uid, $kid, $id, 'voted', ['proposal_id' => (int) $p['proposal_id'], 'note' => $p['title']]);
                }
            }
        });
        Ork3::$Lib->dangeraudit->audit('Corpora::makeCurrent', ['by_whom_id' => $uid, 'DocumentId' => $id], 'Kingdom', $kid, null, ['label' => $doc['label']]);
    }

    public function deleteDraftDocument(int $uid, int $documentId): void
    {
        $this->holding('corpora_document', 'document_id', $documentId, function () use ($uid, $documentId) {
            $doc = $this->document($documentId) ?? throw new BallotRefusal('That version was not found.');
            $this->requireRun($uid, (int) $doc['kingdom_id']);
            if ($doc['status'] !== 'draft') {
                throw new BallotRefusal('Only a draft version can be deleted.');
            }
            $this->atomically(function () use ($documentId) {
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET incorporated_in = NULL WHERE incorporated_in = :d', ['d' => $documentId]);
                $this->run('DELETE FROM ' . DB_PREFIX . 'corpora_document WHERE document_id = :d', ['d' => $documentId]);
            });
        });
    }

    /** Passed proposals not yet written into a version. */
    public function awaitingIncorporation(int $kingdomId): array
    {
        return $this->rows('SELECT proposal_id, title, document_id, changes_json FROM ' . DB_PREFIX . 'corpora_proposal
                            WHERE kingdom_id = :k AND status = \'passed\' AND document_id > 0 AND incorporated_in IS NULL ORDER BY proposal_id', ['k' => $kingdomId]);
    }

    /** The committee keeps the corpora up to date; officers may too. */
    public function canIntegrate(int $uid, int $kingdomId): bool
    {
        return $this->mayReview($uid, $kingdomId);
    }

    /**
     * Passed proposals as tracked changes on the current version. One whose quoted
     * text no longer matches, or that collides with another taken before it, is held
     * back and says why. $only limits it to those proposals.
     *
     * @param  list<int>|null $only
     * @return array{proposals: list<array{proposal_id: int, title: string, held: string, on: bool}>, nodes: list<array<string, mixed>>,
     *               moved: array<string, string>, notes: list<string>, references: int}|null null with no current version
     */
    public function tracked(int $kingdomId, ?array $only = null): ?array
    {
        $current = $this->currentDocument($kingdomId);
        return $current === null ? null : $this->track($current, $this->awaitingIncorporation($kingdomId), $only);
    }

    /** Forwarded proposals still to be voted on, together, so a clash shows before the vote. */
    public function trackedPending(int $kingdomId): ?array
    {
        $current = $this->currentDocument($kingdomId);
        return $current === null ? null : $this->track($current, $this->rows('SELECT proposal_id, title, changes_json FROM ' . DB_PREFIX . 'corpora_proposal
            WHERE kingdom_id = :k AND document_id > 0 AND status IN (\'finalized\', \'scheduled\') ORDER BY proposal_id', ['k' => $kingdomId]), null);
    }

    /** One proposal the viewer may see, marked up in the version it was written against. */
    public function trackedProposal(int $proposalId, int $uid): ?array
    {
        $p = $this->proposal($proposalId, $uid);
        if ($p === null || $p['document'] === null) {
            return null;
        }
        $t = $this->track($p['document'], [['proposal_id' => $proposalId, 'title' => $p['title'], 'changes_json' => json_encode($p['changes'])]], null);
        return $t + ['proposal' => $p];
    }

    /** @return list<string> */
    private static function textsUnder(array $nodes, int $i): array
    {
        return array_map([CorporaOutline::class, 'cleanInput'], array_column(array_slice($nodes, $i + 1, CorporaOutline::endOf($nodes, $i) - $i - 1), 'text'));
    }

    private function track(array $doc, array $proposals, ?array $only): array
    {
        $nodes   = $doc['nodes'];
        $all     = $list = [];
        $touched = [];      // cite => title of the proposal that changes it
        $struck  = [];      // the same, for everything a strike takes with it
        foreach ($proposals as $p) {
            $id      = (int) $p['proposal_id'];
            $on      = $only === null || in_array($id, $only, true);
            $changes = json_decode((string) $p['changes_json'], true) ?: [];
            $why     = $changes ? '' : 'It changes nothing.';
            $mine    = $mineStruck = [];
            foreach ($changes as &$c) {
                $c['by'] = $id;
                $cite    = (string) $c['cite'];
                $i       = CorporaOutline::indexOf($nodes, $cite);
                $edits   = in_array($c['op'], ['amend', 'strike'], true);
                if ($i < 0) {
                    $why = $cite . ' is not in ' . $doc['label'] . '.';
                } elseif ($edits && CorporaOutline::cleanInput((string) ($c['original'] ?? '')) !== CorporaOutline::cleanInput($nodes[$i]['text'])) {
                    $why = $cite . ' no longer reads as it did when this was voted on.';
                } elseif (!$edits && !CorporaOutline::sameAnchor($nodes, $i, (string) ($c['original'] ?? ''))) {
                    $why = $cite . ' is a different provision from the one this was written to follow.';
                } elseif (isset($c['under']) && $c['under'] !== self::textsUnder($nodes, $i)) {
                    $why = 'What is under ' . $cite . ' has changed since voters agreed to strike it.';
                } elseif (isset($struck[$cite])) {
                    $why = $cite . ' is struck by "' . $struck[$cite] . '".';
                } elseif ($edits && isset($touched[$cite])) {
                    $why = $cite . ' is also changed by "' . $touched[$cite] . '".';
                } else {
                    if ($edits) {
                        $mine[$cite] = $p['title'];
                    }
                    if ($c['op'] === 'strike') {
                        for ($j = $i, $end = CorporaOutline::endOf($nodes, $i); $j < $end; $j++) {
                            $under = $nodes[$j]['cite'];
                            if (isset($touched[$under])) {
                                $why = 'It strikes ' . $under . ', which is also changed by "' . $touched[$under] . '".';
                            }
                            $mineStruck[$under] = $p['title'];
                        }
                    }
                }
                if ($why !== '') {
                    break;
                }
            }
            unset($c);
            if ($why === '') {
                $why = CorporaOutline::apply($nodes, array_merge($all, $changes))['errors'][0] ?? '';
            }
            if ($on && $why === '') {
                $all      = array_merge($all, $changes);
                $touched += $mine;
                $struck  += $mineStruck;
            }
            $list[] = ['proposal_id' => $id, 'title' => (string) $p['title'], 'held' => $why, 'on' => $on && $why === ''];
        }
        $r     = CorporaOutline::apply($nodes, $all, true);
        $said  = array_column($r['nodes'], 'text');
        $live  = CorporaOutline::followMoves($r['nodes'], $r['moved']);
        $refs  = 0;
        foreach ($live['changed'] as $i) {
            $n = $live['nodes'][$i];
            if (($n['change'] ?? '') === 'struck') {
                $live['nodes'][$i]['text'] = $said[$i];
                continue;
            }
            $refs++;
            if (!isset($n['change'])) {
                $live['nodes'][$i] = ['change' => 'reference', 'before' => $said[$i]] + $n;
            }
        }
        $notes = [];
        foreach (CorporaOutline::brokenReferences($r['nodes'], $r['moved'], $r['struck']) as $n) {
            if ($n['kind'] !== 'moves') {
                $notes[] = $n['text'];
            }
        }
        foreach ($live['nodes'] as &$n) {
            if (isset($n['before'])) {
                $n += CorporaOutline::difference($n['before'], $n['text']);
            }
        }
        unset($n);
        return ['document' => $doc, 'proposals' => $list, 'nodes' => $live['nodes'], 'moved' => $r['moved'], 'notes' => $notes, 'references' => $refs];
    }

    /**
     * Writes the chosen passed proposals into a new version, renumbered and with
     * references following, and makes it current or leaves it a draft to look over.
     *
     * @param  list<int> $ids
     * @param  string    $revision of the version the reviewer was looking at
     * @return int the new document
     */
    public function integrate(int $uid, int $kingdomId, array $ids, string $label, string $revision, bool $publish): int
    {
        if (!$this->canIntegrate($uid, $kingdomId)) {
            throw BallotRefusal::notAllowed('Only the corpora committee and kingdom officers can do that.');
        }
        $label = self::clip($label, 80);
        if ($label === '') {
            throw new BallotRefusal('Name the new version, such as v5.4.');
        }
        return $this->atomically(function () use ($uid, $kingdomId, $ids, $label, $revision, $publish) {
            // Holding the current version keeps a second reviewer from writing the same proposals in twice.
            $this->row('SELECT document_id FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k AND status = \'current\' FOR UPDATE', ['k' => $kingdomId]);
            $t = $this->tracked($kingdomId, $ids) ?? throw new BallotRefusal('There is no current version to build on.');
            if (!hash_equals($t['document']['revision'], $revision)) {
                throw new BallotRefusal('The corpora changed while you were looking at this. Reload and check it again.');
            }
            $on = [];
            foreach ($t['proposals'] as $p) {
                if ($p['on']) {
                    $on[] = $p['proposal_id'];
                } elseif (in_array($p['proposal_id'], $ids, true)) {
                    throw new BallotRefusal('"' . $p['title'] . '" cannot be written in: ' . $p['held']);
                }
            }
            if (!$on || array_diff($ids, $on)) {
                throw new BallotRefusal('Choose passed proposals that have not been written in yet.');
            }
            $nodes = [];
            foreach ($t['nodes'] as $n) {
                if (($n['change'] ?? '') !== 'struck') {
                    $nodes[] = array_intersect_key($n, ['cite' => 1, 'marker' => 1, 'style' => 1, 'depth' => 1, 'kind' => 1, 'text' => 1]);
                }
            }
            $id = $this->saveDocument($uid, $kingdomId, $label, $nodes, null, null);
            $this->run('UPDATE ' . DB_PREFIX . 'corpora_proposal SET incorporated_in = :d WHERE proposal_id IN (' . implode(',', $on) . ')', ['d' => $id]);
            if ($publish) {
                $this->publish($uid, $this->document($id));
            }
            return $id;
        });
    }

    /** Takes a passed proposal off the waiting list because its change is already in the text. */
    public function settle(int $uid, int $kingdomId, int $proposalId, string $note): void
    {
        if (!$this->canIntegrate($uid, $kingdomId)) {
            throw BallotRefusal::notAllowed('Only the corpora committee and kingdom officers can do that.');
        }
        $p = array_column($this->awaitingIncorporation($kingdomId), null, 'proposal_id')[$proposalId] ?? throw new BallotRefusal('That proposal is not waiting.');
        $note = self::clip($note, 300);
        if ($note === '') {
            throw new BallotRefusal('Say how it was handled. This is public.');
        }
        $doc = $this->currentDocument($kingdomId) ?? throw new BallotRefusal('There is no current version.');
        $this->atomically(function () use ($uid, $kingdomId, $proposalId, $note, $p, $doc) {
            $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['incorporated_in' => (int) $doc['document_id']]);
            $this->record($uid, $kingdomId, (int) $doc['document_id'], 'settled', ['proposal_id' => $proposalId, 'note' => $p['title'] . ': ' . $note]);
        });
    }

    /** Tells the committee and officers that a vote left changes to write in. */
    public function announcePassed(int $kingdomId, int $count): void
    {
        $who = array_merge(array_column($this->committee($kingdomId), 'mundane_id'), array_values($this->officers('kingdom', $kingdomId)));
        foreach (array_unique($who) as $id) {
            if ($this->mayReview($id, $kingdomId)) {
                $this->notify($id, 'corpora', ($count === 1 ? 'A corpora change' : $count . ' corpora changes') . ' passed. Review and write ' . ($count === 1 ? 'it' : 'them') . ' in.', 'Ballot/integrate/' . $kingdomId);
            }
        }
    }

    // -- the public account of changes ---------------------------------------------------

    private function record(int $uid, int $kingdomId, int $documentId, string $kind, array $more = []): int
    {
        return $this->insert('corpora_change', ['kingdom_id' => $kingdomId, 'document_id' => $documentId, 'kind' => $kind, 'by_id' => $uid, 'created_at' => self::now()] + $more);
    }

    /** @return list<array<string, mixed>> newest first; a fix carries its 'diff' and 'table' */
    public function changeLog(int $kingdomId, int $limit = 100): array
    {
        $rows  = $this->rows('SELECT c.*, d.label FROM ' . DB_PREFIX . 'corpora_change c LEFT JOIN ' . DB_PREFIX . 'corpora_document d ON d.document_id = c.document_id
                              WHERE c.kingdom_id = :k ORDER BY c.change_id DESC LIMIT ' . $limit, ['k' => $kingdomId]);
        $names = $this->players(array_column($rows, 'by_id'));
        $now   = $this->currentDocument($kingdomId);
        $texts = array_column($now['nodes'] ?? [], 'text', 'cite');
        foreach ($rows as &$r) {
            $r['by'] = $names[(int) $r['by_id']]['persona'] ?? 'Former player';
            if ($r['kind'] === 'fix') {
                $r += CorporaOutline::difference((string) $r['before_text'], (string) $r['after_text']);
                $r['undoable'] = !$r['undone'] && (int) $r['document_id'] === (int) ($now['document_id'] ?? 0) && ($texts[$r['cite']] ?? null) === $r['after_text'];
            }
        }
        return $rows;
    }

    // -- fixes without a vote ------------------------------------------------------------

    /**
     * Corrects one provision of the current version in place. Only wording that
     * leaves the rule alone gets through; the rest is for a proposal.
     */
    public function fix(int $uid, int $documentId, string $cite, string $original, string $text, string $note): void
    {
        $doc = $this->document($documentId);
        $kid = (int) ($doc['kingdom_id'] ?? 0);
        if ($doc === null || !$this->mayReview($uid, $kid)) {
            throw BallotRefusal::notAllowed('Only the corpora committee and kingdom officers can fix the text.');
        }
        $text = CorporaOutline::cleanInput(self::whole($text, $cite));
        $note = self::clip($note, 300);
        if ($text === CorporaOutline::cleanInput($original)) {
            throw new BallotRefusal('Nothing changed.');
        }
        $judged = CorporaOutline::correction($original, $text);
        if ($judged['stop'] !== '') {
            throw new BallotRefusal($judged['stop']);
        }
        if ($judged['ask'] !== '' && $note === '') {
            throw new BallotRefusal($judged['ask'], 8);
        }
        $this->replaceText($uid, $documentId, $cite, $original, $text, ['note' => $note === '' ? null : $note]);
        foreach ($this->sitting($kid) as $m) {
            if ($m['mundane_id'] !== $uid) {
                $this->notify($m['mundane_id'], 'corpora', $this->persona($uid) . ' corrected ' . $cite . ' without a vote.', 'Ballot/corpora/' . $kid);
            }
        }
    }

    public function undoFix(int $uid, int $changeId): void
    {
        $c = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_change WHERE change_id = :c AND kind = \'fix\'', ['c' => $changeId]) ?? throw new BallotRefusal('That fix was not found.');
        if (!$this->mayReview($uid, (int) $c['kingdom_id'])) {
            throw BallotRefusal::notAllowed('Only the corpora committee and kingdom officers can do that.');
        }
        if ($c['undone']) {
            throw new BallotRefusal('That was already undone.');
        }
        $this->atomically(function () use ($uid, $c, $changeId) {
            $this->replaceText($uid, (int) $c['document_id'], (string) $c['cite'], (string) $c['after_text'], (string) $c['before_text'], ['note' => 'Undid an earlier fix.', 'undone' => 1]);
            $this->patch('corpora_change', 'change_id', $changeId, ['undone' => 1]);
        });
    }

    /** Changes words in the current version, and in every draft and proposal quoting them. */
    private function replaceText(int $uid, int $documentId, string $cite, string $old, string $new, array $log): void
    {
        $this->atomically(function () use ($uid, $documentId, $cite, $old, $new, $log) {
            $this->row('SELECT document_id FROM ' . DB_PREFIX . 'corpora_document WHERE document_id = :d FOR UPDATE', ['d' => $documentId]);
            $doc = $this->document($documentId);
            $i   = CorporaOutline::indexOf($doc['nodes'] ?? [], $cite);
            if ($doc === null || $doc['status'] !== 'current' || $i < 0 || $doc['nodes'][$i]['text'] !== $old) {
                throw new BallotRefusal('That text has changed since you opened the page. Reload and try again.');
            }
            $kid                      = (int) $doc['kingdom_id'];
            $doc['nodes'][$i]['text'] = $new;
            $this->patch('corpora_document', 'document_id', $documentId, ['nodes_json' => self::encode($doc['nodes'])]);
            foreach ($this->rows('SELECT document_id, nodes_json FROM ' . DB_PREFIX . 'corpora_document WHERE kingdom_id = :k AND status = \'draft\' FOR UPDATE', ['k' => $kid]) as $d) {
                $nodes = json_decode((string) $d['nodes_json'], true) ?: [];
                $same  = array_keys(array_column($nodes, 'text'), $old, true);
                if (count($same) === 1) {
                    $nodes[$same[0]]['text'] = $new;
                    $this->patch('corpora_document', 'document_id', (int) $d['document_id'], ['nodes_json' => self::encode($nodes)]);
                }
            }
            // Those still to be decided or written in, or only in a draft, which could be deleted. The rest are the record.
            foreach ($this->rows('SELECT p.proposal_id, p.changes_json FROM ' . DB_PREFIX . 'corpora_proposal p LEFT JOIN ' . DB_PREFIX . 'corpora_document d ON d.document_id = p.incorporated_in
                                  WHERE p.kingdom_id = :k AND p.document_id > 0 AND p.status NOT IN (\'failed\', \'withdrawn\') AND (p.incorporated_in IS NULL OR d.status = \'draft\') FOR UPDATE', ['k' => $kid]) as $p) {
                $changes = json_decode((string) $p['changes_json'], true) ?: [];
                $hit     = false;
                foreach ($changes as &$c) {
                    if ($c['cite'] === $cite && ($c['original'] ?? '') === $old) {
                        $c['original'] = $new;
                        $hit           = true;
                    }
                    foreach (array_keys($c['under'] ?? [], CorporaOutline::cleanInput($old), true) as $u) {
                        $c['under'][$u] = CorporaOutline::cleanInput($new);
                        $hit            = true;
                    }
                }
                unset($c);
                if ($hit) {
                    $this->patch('corpora_proposal', 'proposal_id', (int) $p['proposal_id'], ['changes_json' => self::encode($changes)]);
                }
            }
            $this->record($uid, $kid, $documentId, 'fix', ['cite' => $cite, 'before_text' => $old, 'after_text' => $new] + $log);
        });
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
            $out[] = ['mundane_id' => $id, 'persona' => $names[$id]['persona'] ?? 'Former player', 'park' => $names[$id]['park'] ?? '', 'is_chair' => (bool) $r['is_chair'],
                'sits' => isset($names[$id]) && $names[$id]['kingdom_id'] === $kingdomId && !$names[$id]['suspended']];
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
        // With no corpora on file (document 0) the author quotes the wording instead of finding it.
        $doc = $this->currentDocument($kingdomId);
        $now = self::now();
        return $this->insert('corpora_proposal', [
            'kingdom_id' => $kingdomId, 'document_id' => (int) ($doc['document_id'] ?? 0), 'author_id' => $uid, 'changes_json' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * The corpora a proposal is read against: the current one while it is being worked
     * on. Null for one that quotes its own wording, even if a corpora is added later.
     */
    private function documentFor(array $proposal, bool $working): ?array
    {
        if ((int) $proposal['document_id'] === 0) {
            return null;
        }
        return ($working ? $this->currentDocument((int) $proposal['kingdom_id']) : null) ?? $this->document((int) $proposal['document_id']);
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
        $r['revision'] = self::proposalRevision($r);
        $working       = in_array($status, self::WORKING, true);
        $doc           = $this->documentFor($r, $working);
        $r['changes']  = json_decode((string) $r['changes_json'], true) ?: [];
        $r['author']   = $this->persona((int) $r['author_id']);
        $r['document'] = $doc;
        $r['described'] = CorporaOutline::describe($doc['nodes'] ?? [], $r['changes']);
        $r['checks']   = $working ? CorporaOutline::check($doc['nodes'] ?? [], $r['changes'], $r) : [];
        unset($r['changes_json']);

        $committee      = $this->sitting($kid);
        $onCommittee    = in_array($uid, array_column($committee, 'mundane_id'), true);
        $r['reviews']   = $author || $reviewer ? $this->reviews($proposalId) : [];
        $r['tally']     = $this->reviewTally($r['reviews'], $committee);
        $clean          = !array_filter($r['checks'], fn ($c) => $c['level'] === 'block');
        $r['may']       = [
            'edit'     => ($author && in_array($status, ['draft', 'returned'], true)) || ($reviewer && $status === 'submitted'),
            'submit'   => $author && in_array($status, ['draft', 'returned'], true),
            'withdraw' => $author && in_array($status, ['draft', 'returned', 'submitted', 'finalized'], true),
            'review'   => $reviewer && $status === 'submitted',
            'return'   => $reviewer && in_array($status, ['submitted', 'finalized'], true),
            'vote'     => $onCommittee && $status === 'submitted',
            'finalize' => $reviewer && $status === 'submitted' && $clean && ($r['tally']['size'] === 0 || $r['tally']['forward'] >= $r['tally']['needed']),
        ];
        return $r;
    }

    /** Changes whenever the words do. */
    private static function proposalRevision(array $r): string
    {
        return md5(json_encode(array_map(fn ($f) => (string) $r[$f], ['title', 'summary', 'rationale', 'impact', 'impact_note', 'note', 'changes_json'])));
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

    /** Refuses (code 9) if 'revision' is given and someone else has changed the proposal since, unless 'force'. */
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
            $set['document_id']  = (int) ($doc['document_id'] ?? 0);
        }
        $seen = empty($in['force']) ? (string) ($in['revision'] ?? '') : '';
        $this->atomically(function () use ($proposalId, $set, $p, $seen) {
            $now = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p FOR UPDATE', ['p' => $proposalId]);
            if ($now['status'] !== $p['status']) {
                throw new BallotRefusal('This proposal has moved on since you opened it. Reload the page.');
            }
            if ($seen !== '' && !hash_equals(self::proposalRevision($now), $seen)) {
                throw new BallotRefusal('Someone else changed this proposal since you opened it.', 9);
            }
            $this->patch('corpora_proposal', 'proposal_id', $proposalId, $set);
            if ($p['status'] === 'submitted') {
                // The committee voted on wording that has now changed.
                $this->run('UPDATE ' . DB_PREFIX . 'corpora_review SET live = 0 WHERE proposal_id = :p AND verdict IN (\'forward\', \'against\')', ['p' => $proposalId]);
            }
        });
        return $this->proposal($proposalId, $uid);
    }

    /** The text as given, or a refusal: cutting it short would lose words without saying so. */
    private static function whole($text, string $cite): string
    {
        $text = trim((string) $text);
        if (mb_strlen($text) > self::LONGEST) {
            throw new BallotRefusal(($cite !== '' ? $cite : 'One provision') . ' is too long to save. Split it into shorter provisions of up to ' . number_format(self::LONGEST) . ' characters.');
        }
        return $text;
    }

    private function cleanChanges(array $changes): array
    {
        $out = [];
        foreach (array_slice($changes, 0, 60) as $c) {
            if (!is_array($c) || !in_array($c['op'] ?? '', CorporaOutline::OPS, true)) {
                continue;
            }
            $cite  = self::clip($c['cite'] ?? '', 80);
            $out[] = [
                'op' => $c['op'], 'cite' => $cite, 'original' => self::whole($c['original'] ?? '', $cite),
                'text' => $c['op'] === 'strike' ? '' : CorporaOutline::cleanInput(self::whole($c['text'] ?? '', $cite)),
            ];
        }
        return $out;
    }

    /** Checks and wording for changes still being typed; saves nothing. */
    public function preview(int $kingdomId, array $in): array
    {
        $nodes   = empty($in['quoted']) ? $this->currentDocument($kingdomId)['nodes'] ?? [] : [];
        $changes = $this->cleanChanges((array) ($in['changes'] ?? []));
        return ['described' => CorporaOutline::describe($nodes, $changes), 'checks' => CorporaOutline::check($nodes, $changes, $in)];
    }

    public function submitProposal(int $uid, int $proposalId): void
    {
        $this->holding('corpora_proposal', 'proposal_id', $proposalId, function () use ($uid, $proposalId) {
            $p = $this->requireProposal($proposalId, $uid, 'submit');
            foreach ($p['checks'] as $c) {
                if ($c['level'] === 'block') {
                    throw new BallotRefusal($c['text']);
                }
            }
            $now = self::now();
            $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => 'submitted', 'submitted_at' => $now, 'updated_at' => $now]);
            foreach ($this->sitting((int) $p['kingdom_id']) as $m) {
                if ($m['mundane_id'] !== $uid) {
                    $this->notify($m['mundane_id'], 'corpora', 'Corpora proposal to review: ' . $p['title'], 'Ballot/proposal/' . $proposalId);
                }
            }
        });
    }

    public function withdrawProposal(int $uid, int $proposalId): void
    {
        $this->holding('corpora_proposal', 'proposal_id', $proposalId, function () use ($uid, $proposalId) {
            $p = $this->requireProposal($proposalId, $uid, 'withdraw');
            if ($p['status'] === 'draft') {
                $this->run('DELETE FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p', ['p' => $proposalId]);
                return;
            }
            $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => 'withdrawn', 'updated_at' => self::now()]);
        });
    }

    /**
     * forward | against (committee members), comment | returned | finalized. $seen is
     * the revision the reviewer had in front of them: anything but a comment is
     * refused if the wording has changed since.
     */
    public function review(int $uid, int $proposalId, string $verdict, string $comment, ?string $seen = null): void
    {
        $this->holding('corpora_proposal', 'proposal_id', $proposalId, function () use ($uid, $proposalId, $verdict, $comment, $seen) {
            $need = ['forward' => 'vote', 'against' => 'vote', 'comment' => 'review', 'returned' => 'return', 'finalized' => 'finalize'][$verdict] ?? throw new BallotRefusal('Choose a response.');
            $p    = $this->requireProposal($proposalId, $uid, $need === 'return' ? 'return' : 'review');
            if (!$p['may'][$need]) {
                throw $need === 'vote'
                    ? BallotRefusal::notAllowed('Only committee members vote on forwarding a proposal.')
                    : new BallotRefusal('It needs ' . $p['tally']['needed'] . ' committee votes to forward and no unresolved problems.');
            }
            if ($seen !== null && $verdict !== 'comment' && !hash_equals($p['revision'], $seen)) {
                throw new BallotRefusal('This proposal has changed since you opened it. Copy any comment you typed, then reload the page and read it again.', 9);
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
        });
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
        $r = $this->row('SELECT * FROM ' . DB_PREFIX . 'corpora_proposal WHERE proposal_id = :p AND kingdom_id = :k FOR UPDATE', ['p' => $proposalId, 'k' => $kingdomId])
            ?? throw new BallotRefusal('That proposal was not found.');
        if ($r['status'] !== 'finalized') {
            throw new BallotRefusal('Only a proposal the committee has forwarded can go on an agenda.');
        }
        $doc     = $this->documentFor($r, true);
        $nodes   = $doc['nodes'] ?? [];
        $changes = json_decode((string) $r['changes_json'], true) ?: [];
        foreach (CorporaOutline::check($nodes, $changes, $r) as $c) {
            if ($c['level'] === 'block') {
                throw new BallotRefusal($c['text']);
            }
        }
        // What voters see struck, so nothing added under it later goes too.
        foreach ($nodes ? $changes : [] as $k => $c) {
            if ($c['op'] === 'strike') {
                $changes[$k]['under'] = self::textsUnder($nodes, CorporaOutline::indexOf($nodes, $c['cite']));
            }
        }
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['document_id' => (int) ($doc['document_id'] ?? 0), 'changes_json' => self::encode($changes)]);
        return [
            'title' => $r['title'], 'summary' => $r['summary'], 'rationale' => $r['rationale'], 'impact' => $r['impact'], 'impact_note' => $r['impact_note'],
            'note' => $r['note'], 'author' => $this->persona((int) $r['author_id']), 'version' => $doc['label'] ?? '', 'described' => CorporaOutline::describe($nodes, $changes),
        ];
    }

    /** scheduled when it goes on an agenda, finalized if taken off, passed or failed when certified. */
    public function setVoteStatus(int $proposalId, string $status): void
    {
        $this->patch('corpora_proposal', 'proposal_id', $proposalId, ['status' => $status, 'updated_at' => self::now()]);
    }

    /** Words in quotation marks after $lead, or a table on its own lines. */
    private static function quoted(string $lead, string $text): array
    {
        return CorporaOutline::table($text) === null
            ? [$lead . '"' . CorporaOutline::plain($text) . '"']
            : array_merge($lead === '' ? [''] : [$lead, ''], array_map(fn ($l) => '        ' . $l, explode("\n", $text)), ['']);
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
                $current = array_merge($current, self::quoted('    - ' . $d['spelled'] . ': ', $d['current']));
                foreach ($d['children'] as $c) {
                    $current[] = str_repeat('    ', 1 + $c['depth']) . '- ' . $c['marker'] . '. ' . $c['text'];
                }
            }
            $change[] = '    - ' . $d['instruction'];
            if (CorporaOutline::table($d['text']) !== null) {
                $change = array_merge($change, self::quoted('', $d['text']));
            } elseif ($d['op'] === 'amend') {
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

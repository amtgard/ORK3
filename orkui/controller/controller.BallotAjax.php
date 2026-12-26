<?php

/**
 * Every change to an election, Althing or corpora proposal, one action each.
 *
 * Replies {status:0} plus 'goto' (a Route to open) or data; {status:1|3|5,
 * error} when refused, not allowed, or not logged in. The domain classes decide
 * who may do what; this class checks only the login and the session token.
 */
class Controller_BallotAjax extends Controller
{
    public function __construct($call = null, $id = null)
    {
        parent::__construct($call, $id);
        $this->load_model('Ballot');
    }

    /** @param callable(int, array<string, mixed>): ?array<string, mixed> $do acting player, POST fields */
    private function act(callable $do): void
    {
        $uid = isset($this->session->user_id) ? (int) $this->session->user_id : 0;
        if ($uid <= 0) {
            $this->reply(['status' => 5, 'error' => 'Log in first.']);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->Ballot->csrf_valid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            $this->reply(['status' => 3, 'error' => 'This page has expired. Reload it and try again.']);
        }
        try {
            $this->reply(['status' => 0] + ($do($uid, $_POST) ?? []));
        } catch (BallotRefusal $e) {
            $this->reply(['status' => $e->getCode() ?: 1, 'error' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            logtrace('BallotAjax', $e->getMessage());
            $this->reply(['status' => 1, 'error' => 'That could not be saved. Nothing was changed.']);
        }
    }

    private function reply(array $data): void
    {
        header('Content-Type: application/json');
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    // -- ballots ---------------------------------------------------------------

    public function create()
    {
        $this->act(fn ($uid, $in) => ['goto' => 'Ballot/manage/' . $this->Ballot->ballot()->create($uid, $in)]);
    }

    public function update()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->update($uid, (int) $in['ballot_id'], $in));
    }

    public function post()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->post($uid, (int) $in['ballot_id']));
    }

    public function extend()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->extend($uid, (int) $in['ballot_id'], (string) $in['vote_close_at']));
    }

    public function cancel()
    {
        $this->act(function ($uid, $in) {
            $b   = $this->Ballot->ballot();
            $row = $b->load((int) $in['ballot_id']);
            $b->cancel($uid, (int) $in['ballot_id'], (string) ($in['why'] ?? ''));
            return ['goto' => 'Ballot/index/' . ucfirst($row['scope_type']) . '/' . $row['scope_id']];
        });
    }

    public function item()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->ballot()->saveItem($uid, (int) $in['ballot_id'], $in);
        });
    }

    public function item_remove()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->removeItem($uid, (int) $in['item_id']));
    }

    public function reorder()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->reorder($uid, (int) $in['ballot_id'], (array) ($in['item_ids'] ?? [])));
    }

    public function carry()
    {
        $this->act(fn ($uid, $in) => ['goto' => 'Ballot/manage/' . $this->Ballot->ballot()->carry($uid, (int) $in['item_id'], (int) ($in['to'] ?? 0))]);
    }

    public function declare_for()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->declare($uid, (int) $in['item_id'], (string) ($in['statement'] ?? ''), !empty($in['attested'])));
    }

    public function candidate()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->enterCandidate($uid, (int) $in['item_id'], (int) ($in['mundane_id'] ?? 0), (string) ($in['statement'] ?? '')));
    }

    public function withdraw()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->withdraw($uid, (int) $in['candidate_id']));
    }

    public function decide()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->decideCandidate($uid, (int) $in['candidate_id'], ($in['as'] ?? '') === 'qualified', (string) ($in['note'] ?? '')));
    }

    public function roll_refresh()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->ballot()->refreshRoll($uid, (int) $in['ballot_id']);
        });
    }

    public function roll_seed()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->ballot()->seedRoll($uid, (int) $in['ballot_id']);
        });
    }

    public function roll_override()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->overrideRoll($uid, (int) $in['ballot_id'], (int) ($in['mundane_id'] ?? 0), (string) ($in['to'] ?? ''), (string) ($in['note'] ?? '')));
    }

    public function cast()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->cast($uid, (int) $in['ballot_id'], (array) ($in['choice'] ?? [])));
    }

    public function paper()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->paperVoter($uid, (int) $in['ballot_id'], (int) ($in['mundane_id'] ?? 0), !empty($in['voted'])));
    }

    public function paper_counts()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->savePaperCounts($uid, (int) $in['ballot_id'], (array) ($in['counts'] ?? [])));
    }

    public function tie()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->breakTie($uid, (int) $in['item_id'], (string) ($in['choice'] ?? ''), (string) ($in['note'] ?? '')));
    }

    public function certify()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->certify($uid, (int) $in['ballot_id']));
    }

    public function runoff()
    {
        $this->act(fn ($uid, $in) => ['goto' => 'Ballot/manage/' . $this->Ballot->ballot()->runoff($uid, (int) $in['item_id'])]);
    }

    public function seat()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->ballot()->seat($uid, (int) $in['item_id'], (string) $this->session->token));
    }

    // -- corpora -----------------------------------------------------------------

    public function propose()
    {
        $this->act(fn ($uid, $in) => ['goto' => 'Ballot/proposal/' . $this->Ballot->corpora()->createProposal($uid, (int) $in['kingdom_id'])]);
    }

    /** Fields plus 'changes' as JSON. */
    private static function proposalFields(array $in): array
    {
        if (isset($in['changes'])) {
            $in['changes'] = json_decode((string) $in['changes'], true);
            if (!is_array($in['changes'])) {
                throw new BallotRefusal('The changes could not be read. Reload the page and try again.');
            }
        }
        return $in;
    }

    public function proposal_preview()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->preview((int) $in['kingdom_id'], self::proposalFields($in)));
    }

    public function proposal_save()
    {
        $this->act(function ($uid, $in) {
            $p = $this->Ballot->corpora()->saveProposal($uid, (int) $in['proposal_id'], self::proposalFields($in));
            return ['described' => $p['described'], 'checks' => $p['checks'], 'revision' => $p['revision']];
        });
    }

    public function proposal_submit()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->corpora()->saveProposal($uid, (int) $in['proposal_id'], self::proposalFields($in));
            $this->Ballot->corpora()->submitProposal($uid, (int) $in['proposal_id']);
        });
    }

    public function proposal_withdraw()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->corpora()->withdrawProposal($uid, (int) $in['proposal_id']);
            return ['goto' => 'Ballot/proposals/' . (int) $in['kingdom_id']];
        });
    }

    public function proposal_review()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->review($uid, (int) $in['proposal_id'], (string) ($in['verdict'] ?? ''), (string) ($in['comment'] ?? ''), (string) ($in['revision'] ?? '')));
    }

    public function corpora_import()
    {
        $this->act(function ($uid, $in) {
            $r = $this->Ballot->corpora()->importDocument($uid, (int) $in['kingdom_id'], $in);
            return $r + ['goto' => 'Ballot/corpora/' . (int) $in['kingdom_id'] . '/' . $r['document_id']];
        });
    }

    public function corpora_current()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->makeCurrent($uid, (int) $in['document_id'], !empty($in['replace'])));
    }

    public function corpora_delete()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->corpora()->deleteDraftDocument($uid, (int) $in['document_id']);
            return ['goto' => 'Ballot/corpora/' . (int) $in['kingdom_id']];
        });
    }

    public function corpora_start()
    {
        $this->act(fn ($uid, $in) => ['goto' => 'Ballot/outline/' . $this->Ballot->corpora()->startDraft($uid, (int) $in['kingdom_id'], (string) ($in['label'] ?? ''), (int) ($in['from'] ?? 0))]);
    }

    public function corpora_details()
    {
        $this->act(function ($uid, $in) {
            $this->Ballot->corpora()->saveDetails($uid, (int) $in['document_id'], $in);
        });
    }

    /** The editor's whole outline, 'blocks' as JSON. */
    public function outline_save()
    {
        $this->act(function ($uid, $in) {
            $blocks = json_decode((string) ($in['blocks'] ?? ''), true);
            if (!is_array($blocks)) {
                throw new BallotRefusal('The document did not arrive whole. Try saving again.');
            }
            return $this->Ballot->corpora()->saveOutline($uid, (int) $in['document_id'], (string) ($in['revision'] ?? ''), array_values($blocks), !empty($in['force']), !empty($in['follow']), array_map('intval', (array) ($in['keep'] ?? [])));
        });
    }

    public function corpora_read()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->readPasted($uid, (int) $in['kingdom_id'], (string) ($in['text'] ?? '')));
    }

    public function corpora_fix()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->fix($uid, (int) $in['document_id'], (string) ($in['cite'] ?? ''), str_replace("\r", '', (string) ($in['original'] ?? '')), (string) ($in['text'] ?? ''), (string) ($in['note'] ?? '')));
    }

    public function corpora_unfix()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->undoFix($uid, (int) $in['change_id']));
    }

    public function integrate()
    {
        $this->act(function ($uid, $in) {
            $id = $this->Ballot->corpora()->integrate($uid, (int) $in['kingdom_id'], array_map('intval', (array) ($in['proposal_ids'] ?? [])), (string) ($in['label'] ?? ''), (string) ($in['revision'] ?? ''), !empty($in['publish']));
            return ['goto' => 'Ballot/corpora/' . (int) $in['kingdom_id'] . (empty($in['publish']) ? '/' . $id : '')];
        });
    }

    public function settle()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->settle($uid, (int) $in['kingdom_id'], (int) $in['proposal_id'], (string) ($in['note'] ?? '')));
    }

    public function committee()
    {
        $this->act(fn ($uid, $in) => $this->Ballot->corpora()->setCommitteeMember($uid, (int) $in['kingdom_id'], (int) ($in['mundane_id'] ?? 0), empty($in['remove']), !empty($in['chair'])));
    }
}

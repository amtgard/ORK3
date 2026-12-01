<?php

declare(strict_types=1);

/**
 * R-18: the qualification test read routes (catalog section 17) through the real kernel and the compiled routes. Run
 * `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 *
 * Fixtures: two kingdoms (K under test, K2 sharing to the library); in K a test manager, a kingdom editor, a stranger and
 * two takers; questions, versions (sets), answers, reports and attempts with their snapshots. No real account is used;
 * every row is removed in tearDown (the composite-key link rows by hand, the rest through the fixture).
 */
final class QualTestsTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private string $tag;
    private int $k;
    private int $k2;
    private int $mgr;      // listed in qual_manager of K
    private int $editor;   // kingdom edit authority of K
    private int $stranger;
    private int $mgr2;     // manager of K2 only
    private int $taker;
    private int $taker2;
    private int $q1;       // K reeve, active, in the live and the draft version
    private int $q2;       // K reeve, archived, in the draft
    private int $q3;       // K reeve, active multi, live only
    private int $q4;       // K reeve, active, unused, copied from k2q1
    private int $qc;       // K corpora, unused
    private int $k2q1;     // K2 live, copied by K
    private int $k2q2;     // K2 draft only
    private int $k2q3;     // K2 live, available to K
    private int $live;     // K reeve published set
    private int $draft;    // K reeve draft set
    private int $k2live;
    private int $k2draft;
    /** @var list<int> */
    private array $sets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'QT' . bin2hex(random_bytes(3));
        $t = $this->tag;
        $this->k = $this->fx->insert('kingdom', ['name' => "QTK$t", 'abbreviation' => 'QK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->k2 = $this->fx->insert('kingdom', ['name' => "QTS$t", 'abbreviation' => 'QS', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $park = $this->fx->insert('park', ['kingdom_id' => $this->k, 'name' => "QTP$t", 'abbreviation' => 'QP', 'active' => 'Active']);
        $home = ['kingdom_id' => $this->k, 'park_id' => $park];
        $this->mgr = $this->fx->player(['persona' => "Mgr$t"] + $home + $plain);
        $this->editor = $this->fx->player($home + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->mgr2 = $this->fx->player(['kingdom_id' => $this->k2, 'park_id' => 0] + $plain);
        $this->taker = $this->fx->player(['persona' => "Taker$t", 'given_name' => "TGiven$t", 'surname' => "TSur$t", 'email' => "taker$t@example.org"] + $home + $plain);
        $this->taker2 = $this->fx->player(['persona' => "Taker2$t"] + $home + $plain);
        $this->fx->insert('authorization', ['mundane_id' => $this->editor, 'kingdom_id' => $this->k, 'park_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->fx->insert('qual_manager', ['kingdom_id' => $this->k, 'mundane_id' => $this->mgr, 'added_at' => '2026-03-14 09:00:00']);
        $this->fx->insert('qual_manager', ['kingdom_id' => $this->k2, 'mundane_id' => $this->mgr2, 'added_at' => '2026-03-15 09:00:00']);

        $this->fx->insert('qual_config', ['kingdom_id' => $this->k, 'test_type' => 'reeve', 'question_count' => 2, 'pass_percent' => 80, 'valid_days' => 200, 'valid_until' => '2027-06-30', 'max_retakes' => 3, 'share_questions' => 1, 'instructions' => "INSTR$t", 'rules_version' => 'RV1', 'show_correct_on_incorrect' => 0]);
        $this->fx->insert('qual_config', ['kingdom_id' => $this->k2, 'test_type' => 'reeve', 'share_questions' => 1]);

        $q = fn (int $k, string $type, string $text, string $mode, string $status, array $more = []) => $this->fx->insert('qual_question', $more + [
            'kingdom_id' => $k, 'test_type' => $type, 'question_text' => $text, 'answer_mode' => $mode, 'status' => $status, 'created_at' => '2026-04-01 10:00:00',
        ]);
        $ans = function (int $qid, array $opts): void {
            foreach ($opts as $text => $correct) {
                $this->fx->insert('qual_answer', ['qual_question_id' => $qid, 'answer_text' => (string) $text, 'is_correct' => $correct ? 1 : 0]);
            }
        };
        $this->k2q1 = $q($this->k2, 'reeve', "K2 shared one $t", 'single', 'active');
        $this->k2q2 = $q($this->k2, 'reeve', "K2 draft only $t", 'single', 'active');
        $this->k2q3 = $q($this->k2, 'reeve', "K2 shared three $t", 'single', 'active');
        $ans($this->k2q1, ["K2A1 $t" => true, "K2A2 $t" => false]);
        $ans($this->k2q2, ["K2DRAFTKEY $t" => true, "K2DRAFTWRONG $t" => false]);
        $ans($this->k2q3, ["K2KEYCANARY $t" => true, "K2WRONG3 $t" => false]);

        $this->q1 = $q($this->k, 'reeve', "Q1 text $t", 'single', 'active');
        $this->q2 = $q($this->k, 'reeve', "Q2 text $t", 'single', 'archived');
        $this->q3 = $q($this->k, 'reeve', "Q3 text $t", 'multi', 'active');
        $this->q4 = $q($this->k, 'reeve', "Q4 text $t", 'single', 'active', ['source_question_id' => $this->k2q1]);
        $this->qc = $q($this->k, 'corpora', "QC text $t", 'single', 'active');
        $ans($this->q1, ["Q1KEY $t" => true, "Q1WRONGA $t" => false, "Q1WRONGB $t" => false]);
        $ans($this->q2, ["Q2KEY $t" => true, "Q2WRONG $t" => false]);
        $ans($this->q3, ["Q3KEYA $t" => true, "Q3KEYB $t" => true, "Q3WRONG $t" => false]);
        $ans($this->q4, ["Q4KEY $t" => true, "Q4WRONG $t" => false]);
        $ans($this->qc, ["QCKEY $t" => true, "QCWRONG $t" => false]);
        $this->fx->insert('qual_question_stat', ['qual_question_id' => $this->q1, 'times_answered' => 10, 'times_correct' => 7]);

        $set = function (int $k, string $name, string $status, string $rules, array $members): int {
            $id = $this->fx->insert('qual_question_set', [
                'kingdom_id' => $k, 'test_type' => 'reeve', 'name' => $name, 'rules_version' => $rules, 'status' => $status,
                'created_at' => '2026-04-02 10:00:00', 'published_at' => $status === 'published' ? '2026-04-03 10:00:00' : null,
            ]);
            $this->sets[] = $id;
            foreach ($members as $m) {
                $this->fx->insert('qual_set_question', ['qual_question_set_id' => $id, 'qual_question_id' => $m]);
            }
            return $id;
        };
        $this->live = $set($this->k, "Live $t", 'published', 'RV1', [$this->q1, $this->q3]);
        $this->draft = $set($this->k, "Draft $t", 'draft', 'RV2', [$this->q1, $this->q2]);
        $this->k2live = $set($this->k2, "K2 live $t", 'published', 'K2RULES', [$this->k2q1, $this->k2q3]);
        $this->k2draft = $set($this->k2, "K2 draft $t", 'draft', 'K2RULES', [$this->k2q2]);

        $this->fx->insert('qual_report', ['qual_question_id' => $this->q1, 'player_id' => $this->taker, 'reason' => 'wording', 'comment' => "REPORTNOTE$t", 'created_at' => '2026-05-01 10:00:00']);
        $this->fx->insert('qual_report', ['qual_question_id' => $this->k2q3, 'player_id' => $this->taker, 'reason' => 'other', 'comment' => '', 'created_at' => '2026-05-02 10:00:00']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            if ($this->sets !== []) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'qual_set_question WHERE qual_question_set_id IN (' . implode(',', $this->sets) . ')');
            }
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'qual_question_stat WHERE qual_question_id = ' . (int) $this->q1);
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function as(?int $actor, string $path, array $query = []): \Ork\Api\Kernel\Response
    {
        $opts = ['query' => $query, 'key' => ['key_type' => 'secret', 'scopes' => ['qualtests:manage', 'qualtests:take']]];
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call('GET', $path, $opts);
    }

    private function base(?int $kingdom = null, string $type = 'reeve'): string
    {
        return '/v2/kingdoms/' . ($kingdom ?? $this->k) . '/qual-tests/' . $type;
    }

    // ---- R-18.1: config, managers, questions, question, library -----------------------------------------------

    public function testBoundaryCasesDispatchOne(): void
    {
        $kt = ['kingdom_id' => $this->k, 'type' => 'reeve'];
        $this->assertBoundary('getKingdomQualTestConfig', $kt);
        $this->assertBoundary('listKingdomQualTestManagers', $kt);
        $this->assertBoundary('listKingdomQualTestQuestions', $kt);
        $this->assertBoundary('getQualQuestion', ['qual_question_id' => $this->q1]);
        $this->assertBoundary('listKingdomQualTestLibrary', $kt);
    }

    public function testConfigForAManagerAndForAKingdomEditor(): void
    {
        foreach ([$this->mgr, $this->editor] as $actor) {
            $r = $this->as($actor, $this->base() . '/config');
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'QualTestConfiguration');
            $d = $this->json($r)['data'];
            $this->assertTrue($d['configured']);
            $this->assertSame($this->k, $d['kingdom_id']);
            $this->assertSame(2, $d['question_count']);
            $this->assertSame(80, $d['pass_percent']);
            $this->assertSame(200, $d['valid_days']);
            $this->assertSame('2027-06-30', $d['valid_until']);
            $this->assertSame(3, $d['max_retakes']);
            $this->assertTrue($d['share_questions']);
            $this->assertSame("INSTR{$this->tag}", $d['instructions']);
            $this->assertSame('RV1', $d['rules_version']);
            $this->assertFalse($d['show_correct_on_incorrect']);
            $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control')); // an actor's answer is never shared-cached
        }
    }

    public function testConfigDefaultsWhenNeverSavedAndRefusals(): void
    {
        $d = $this->json($this->as($this->mgr, $this->base($this->k, 'corpora') . '/config'))['data'];
        $this->assertFalse($d['configured']);
        $this->assertSame(10, $d['question_count']);
        $this->assertSame('corpora', $d['test_type']);
        $this->assertNull($d['valid_until']);
        $this->assertNull($d['instructions']);
        $this->assertProblem($this->as($this->stranger, $this->base() . '/config'), 403, 'forbidden');
        $this->assertProblem($this->as($this->mgr2, $this->base() . '/config'), 403, 'forbidden'); // a manager of another kingdom
        $this->assertProblem($this->as($this->taker, $this->base() . '/config'), 403, 'forbidden');
        $this->assertProblem($this->as($this->mgr, '/v2/kingdoms/2147000000/qual-tests/reeve/config'), 404, 'not_found');
        $this->assertSame(422, $this->as($this->mgr, $this->base($this->k, 'sword') . '/config')->status);
    }

    public function testManagersListNamesTheManagersOfThatKingdomOnly(): void
    {
        $r = $this->as($this->mgr, $this->base() . '/managers');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualManager');
        $rows = $this->json($r)['data'];
        $this->assertSame([$this->mgr], array_column($rows, 'player_id'));
        $this->assertSame("Mgr{$this->tag}", $rows[0]['persona']);
        $this->assertSame("QTP{$this->tag}", $rows[0]['park_name']);
        $this->assertSame('2026-03-14T09:00:00', $rows[0]['added_at']);
        $this->assertSame(1, $this->json($r)['meta']['count']);
        $this->assertProblem($this->as($this->stranger, $this->base() . '/managers'), 403, 'forbidden');
        $this->assertStringNotContainsString("taker{$this->tag}@", (string) $r->body);
    }

    public function testQuestionBankRowsCarryFlagsAndNeverTheKey(): void
    {
        $r = $this->as($this->mgr, $this->base() . '/questions');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionBankRow');
        $body = $this->json($r);
        $rows = array_column($body['data'], null, 'qual_question_id');
        $this->assertEqualsCanonicalizing([$this->q1, $this->q2, $this->q3, $this->q4], array_keys($rows));
        $this->assertSame(4, $body['meta']['count']);
        $this->assertFalse($body['meta']['truncated']);
        $this->assertTrue($rows[$this->q1]['in_live']);
        $this->assertTrue($rows[$this->q1]['in_draft']);
        $this->assertFalse($rows[$this->q1]['unused']);
        $this->assertSame(3, $rows[$this->q1]['answer_count']);
        $this->assertSame(1, $rows[$this->q1]['correct_count']);
        $this->assertSame(10, $rows[$this->q1]['times_answered']);
        $this->assertSame(7, $rows[$this->q1]['times_correct']);
        $this->assertSame(1, $rows[$this->q1]['report_count']);
        $this->assertSame('archived', $rows[$this->q2]['status']);
        $this->assertFalse($rows[$this->q2]['in_live']);
        $this->assertTrue($rows[$this->q2]['in_draft']);
        $this->assertSame('multi', $rows[$this->q3]['answer_mode']);
        $this->assertTrue($rows[$this->q4]['unused']);
        $this->assertSame($this->k2q1, $rows[$this->q4]['source_question_id']);
        $this->assertSame("QTS{$this->tag}", $rows[$this->q4]['source_kingdom_name']);
        $this->assertNull($rows[$this->q1]['source_question_id']);
        $this->assertNull($rows[$this->q1]['source_kingdom_name']);
        $this->assertSame('2026-04-01T10:00:00', $rows[$this->q1]['created_at']);
        // the bank is key-free: not one answer text, not the correct text, no key property
        foreach (['Q1KEY', 'Q3KEYA', 'WRONG', 'is_correct', 'correct_text'] as $canary) {
            $this->assertStringNotContainsString($canary, (string) $r->body);
        }
        // the other test type and other kingdoms are separate banks
        $this->assertSame([$this->qc], array_column($this->json($this->as($this->mgr, $this->base($this->k, 'corpora') . '/questions'))['data'], 'qual_question_id'));
        $this->assertProblem($this->as($this->mgr2, $this->base() . '/questions'), 403, 'forbidden');
        $this->assertProblem($this->as($this->stranger, $this->base() . '/questions'), 403, 'forbidden');
    }

    public function testQuestionReadsTheKeyForItsOwnKingdomsManagersOnly(): void
    {
        $r = $this->as($this->mgr, '/v2/qual-questions/' . $this->q3);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionWithKey');
        $d = $this->json($r)['data'];
        $this->assertSame($this->q3, $d['qual_question_id']);
        $this->assertSame($this->k, $d['kingdom_id']);
        $this->assertSame('reeve', $d['test_type']);
        $this->assertSame('multi', $d['answer_mode']);
        $this->assertSame('active', $d['status']);
        $key = array_column($d['answers'], 'is_correct', 'answer_text');
        $this->assertSame(["Q3KEYA {$this->tag}" => true, "Q3KEYB {$this->tag}" => true, "Q3WRONG {$this->tag}" => false], $key);
        $this->assertSame(200, $this->as($this->editor, '/v2/qual-questions/' . $this->q3)->status);
        // another kingdom's manager, a stranger and an unknown id are all 404: the row's existence is not revealed
        foreach ([$this->mgr2, $this->stranger, $this->taker] as $actor) {
            $this->assertProblem($this->as($actor, '/v2/qual-questions/' . $this->q3), 404, 'not_found');
        }
        $this->assertProblem($this->as($this->mgr, '/v2/qual-questions/2147000000'), 404, 'not_found');
        $this->assertProblem($this->as($this->mgr, '/v2/qual-questions/' . $this->k2q1), 404, 'not_found'); // K's manager, K2's question
    }

    public function testLibraryHoldsOnlyOtherKingdomsLiveQuestionsWithoutKey(): void
    {
        $r = $this->as($this->mgr, $this->base() . '/library');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestion');
        $body = $this->json($r);
        $this->assertSame([$this->k2q3], array_column($body['data'], 'qual_question_id'));
        $item = $body['data'][0];
        $this->assertSame($this->k2, $item['kingdom_id']);
        $this->assertSame("QTS{$this->tag}", $item['kingdom_name']);
        $this->assertSame('K2RULES', $item['rules_version']);
        $this->assertSame(1, $item['report_count']);
        $this->assertEqualsCanonicalizing(["K2KEYCANARY {$this->tag}", "K2WRONG3 {$this->tag}"], array_column($item['answers'], 'answer_text'));
        $this->assertSame(['answer_text'], array_keys($item['answers'][0]));
        $this->assertSame(2, $body['meta']['shared']);
        $this->assertSame(1, $body['meta']['already_have']);
        $this->assertSame(1, $body['meta']['available']);
        $this->assertSame('RV2', $body['meta']['my_rules_version']); // the draft is the version being built
        $this->assertFalse($body['meta']['truncated']);
        // the key and the other kingdom's draft never appear
        $this->assertStringNotContainsString('is_correct', (string) $r->body);
        $this->assertStringNotContainsString('K2DRAFT', (string) $r->body);
        $this->assertStringNotContainsString("K2 shared one {$this->tag}", (string) $r->body); // already copied
    }

    public function testLibraryRefusals(): void
    {
        $this->assertProblem($this->as($this->stranger, $this->base() . '/library'), 403, 'forbidden');
        $this->assertProblem($this->as($this->mgr, $this->base($this->k, 'corpora') . '/library'), 404, 'not_found'); // reeve only
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'qual_config SET share_questions = 0 WHERE kingdom_id = ' . $this->k);
        $this->assertProblem($this->as($this->mgr, $this->base() . '/library'), 403, 'forbidden'); // not opted in
    }

    // ---- R-18.2: sets, export.txt, preview, question reports ---------------------------------------------------

    private function streamBody(\Ork\Api\Kernel\Response $r): string
    {
        $this->assertNotNull($r->emit, 'a stream response');
        ob_start();
        ($r->emit)();
        return (string) ob_get_clean();
    }

    public function testBoundaryCasesDispatchTwo(): void
    {
        $kt = ['kingdom_id' => $this->k, 'type' => 'reeve'];
        $this->assertBoundary('listKingdomQualTestSets', $kt);
        $this->assertBoundary('getQualSetExportTxt', ['qual_set_id' => $this->live]);
        $this->assertBoundary('getKingdomQualTestPreview', $kt);
        $this->assertBoundary('listQualQuestionReports', ['qual_question_id' => $this->q1]);
    }

    public function testSetsListTheVersionsPublishedFirst(): void
    {
        $r = $this->as($this->mgr, $this->base() . '/sets');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualSet');
        $body = $this->json($r);
        $this->assertSame([$this->live, $this->draft], array_column($body['data'], 'qual_set_id'));
        $this->assertSame(2, $body['meta']['count']);
        [$live, $draft] = $body['data'];
        $this->assertSame('published', $live['status']);
        $this->assertSame("Live {$this->tag}", $live['name']);
        $this->assertSame('RV1', $live['rules_version']);
        $this->assertSame(2, $live['member_count']);
        $this->assertSame(2, $live['total_count']);
        $this->assertSame('2026-04-03T10:00:00', $live['published_at']);
        $this->assertSame('draft', $draft['status']);
        $this->assertSame(1, $draft['member_count']); // q2 is archived: not reachable by a draw
        $this->assertSame(2, $draft['total_count']);  // but the version still contained it
        $this->assertNull($draft['published_at']);
        $this->assertSame('2026-04-02T10:00:00', $draft['created_at']);
        $this->assertSame([], $this->json($this->as($this->mgr, $this->base($this->k, 'corpora') . '/sets'))['data']);
        $this->assertProblem($this->as($this->stranger, $this->base() . '/sets'), 403, 'forbidden');
        $this->assertProblem($this->as($this->mgr2, $this->base() . '/sets'), 403, 'forbidden');
    }

    public function testExportTxtIsTheSetInTheImportFormatWithoutArchivedQuestions(): void
    {
        $t = $this->tag;
        $r = $this->as($this->mgr, '/v2/qual-sets/' . $this->live . '/export.txt');
        $this->assertSame(200, $r->status);
        $this->assertStringStartsWith('text/plain', $this->header($r, 'Content-Type'));
        $this->assertStringContainsString('attachment; filename="', $this->header($r, 'Content-Disposition'));
        $this->assertStringContainsString('.txt"', $this->header($r, 'Content-Disposition'));
        $lines = explode("\n", $this->streamBody($r));
        $expected = [
            "Q1 text $t", "*Q1KEY $t", "Q1WRONGA $t", "Q1WRONGB $t", '',
            '[multi]', "Q3 text $t", "*Q3KEYA $t", "*Q3KEYB $t", "Q3WRONG $t", '',
        ];
        $this->assertSame($expected, $lines);
        // the draft holds an archived question: it is skipped, as the website skips it
        $draft = $this->streamBody($this->as($this->editor, '/v2/qual-sets/' . $this->draft . '/export.txt'));
        $this->assertStringContainsString("Q1 text $t", $draft);
        $this->assertStringNotContainsString("Q2 text $t", $draft);
        $this->assertStringNotContainsString('Q2KEY', $draft);
    }

    public function testExportTxtIsThe404ForAnyoneButTheSetsKingdomManagers(): void
    {
        // the set's kingdom comes from the row, never the request: another kingdom's manager cannot read this bank
        foreach ([$this->mgr2, $this->stranger, $this->taker] as $actor) {
            $this->assertProblem($this->as($actor, '/v2/qual-sets/' . $this->live . '/export.txt'), 404, 'not_found');
        }
        $this->assertProblem($this->as($this->mgr, '/v2/qual-sets/' . $this->k2live . '/export.txt'), 404, 'not_found');
        $this->assertProblem($this->as($this->mgr, '/v2/qual-sets/2147000000/export.txt'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/qual-sets/' . $this->live . '/export.txt', ['key' => ['key_type' => 'secret', 'scopes' => ['qualtests:manage']]]), 401, 'actor_required');
    }

    public function testPreviewDrawsTheWorkingVersionWithItsKey(): void
    {
        $t = $this->tag;
        // default: the draft when one is open (question_count 2, but the draft has one active question)
        $short = $this->as($this->mgr, $this->base() . '/preview');
        $this->assertProblem($short, 409, 'conflict');
        $this->assertStringContainsString('Add 1 more', (string) $this->json($short)['detail']);
        // the live version has the two active questions the test draws
        $r = $this->as($this->mgr, $this->base() . '/preview', ['qual_set_id' => $this->live]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualTestPreview');
        $d = $this->json($r)['data'];
        $this->assertSame($this->live, $d['qual_set_id']);
        $this->assertSame("Live $t", $d['set_name']);
        $this->assertSame('published', $d['set_status']);
        $this->assertSame('RV1', $d['rules_version']);
        $this->assertSame(80, $d['pass_percent']);
        $this->assertSame(2, $d['question_count']);
        $this->assertEqualsCanonicalizing([$this->q1, $this->q3], array_column($d['questions'], 'qual_question_id'));
        $q1 = $d['questions'][array_search($this->q1, array_column($d['questions'], 'qual_question_id'), true)];
        $this->assertSame($this->k, $q1['kingdom_id']);
        $this->assertSame('reeve', $q1['test_type']);
        $this->assertSame('active', $q1['status']);
        $key = array_column($q1['answers'], 'is_correct', 'answer_text');
        ksort($key);
        $this->assertSame(["Q1KEY $t" => true, "Q1WRONGA $t" => false, "Q1WRONGB $t" => false], $key); // answer order is random
        // a version of another kingdom or the other test type is 404, never drawn
        $this->assertProblem($this->as($this->mgr, $this->base() . '/preview', ['qual_set_id' => $this->k2live]), 404, 'not_found');
        $this->assertProblem($this->as($this->mgr, $this->base($this->k, 'corpora') . '/preview', ['qual_set_id' => $this->live]), 404, 'not_found');
        $this->assertProblem($this->as($this->mgr, $this->base($this->k, 'corpora') . '/preview'), 404, 'not_found'); // no version at all
        $this->assertSame(422, $this->as($this->mgr, $this->base() . '/preview', ['qual_set_id' => 0])->status);
        $this->assertProblem($this->as($this->stranger, $this->base() . '/preview', ['qual_set_id' => $this->live]), 403, 'forbidden');
        $this->assertProblem($this->as($this->mgr2, $this->base() . '/preview', ['qual_set_id' => $this->live]), 403, 'forbidden');
    }

    public function testPreviewIsAPureRead(): void
    {
        $count = fn (): array => [
            (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'qual_attempt WHERE kingdom_id = ' . $this->k)->fetchColumn(),
            (int) $this->pdo->query('SELECT COALESCE(SUM(times_answered), 0) FROM ' . DB_PREFIX . 'qual_question_stat WHERE qual_question_id IN (' . $this->q1 . ',' . $this->q3 . ')')->fetchColumn(),
        ];
        $before = $count();
        $this->assertSame(200, $this->as($this->mgr, $this->base() . '/preview', ['qual_set_id' => $this->live])->status);
        $this->assertSame($before, $count());
    }

    public function testQuestionReportsListWhoReportedAndTheCounts(): void
    {
        $r = $this->as($this->mgr, '/v2/qual-questions/' . $this->q1 . '/reports');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'QualQuestionReports');
        $d = $this->json($r)['data'];
        $this->assertSame(['total' => 1, 'wording' => 1, 'correct' => 0, 'outdated' => 0, 'other' => 0], $d['counts']);
        $this->assertCount(1, $d['reporters']);
        $this->assertSame($this->taker, $d['reporters'][0]['player_id']);
        $this->assertSame("Taker{$this->tag}", $d['reporters'][0]['persona']);
        $this->assertSame('wording', $d['reporters'][0]['reason']);
        $this->assertSame("REPORTNOTE{$this->tag}", $d['reporters'][0]['comment']);
        $this->assertSame('2026-05-01T10:00:00', $d['reporters'][0]['created_at']);
        // the reporter's real name and email stay out of it
        foreach (["TGiven{$this->tag}", "TSur{$this->tag}", "taker{$this->tag}@"] as $canary) {
            $this->assertStringNotContainsString($canary, (string) $r->body);
        }
        // a question with no reports: zero counts, no reporters
        $none = $this->json($this->as($this->mgr, '/v2/qual-questions/' . $this->q3 . '/reports'))['data'];
        $this->assertSame(0, $none['counts']['total']);
        $this->assertSame([], $none['reporters']);
        // not for a stranger, another kingdom's manager, or the reporter: 404, the row is not revealed
        foreach ([$this->stranger, $this->mgr2, $this->taker] as $actor) {
            $this->assertProblem($this->as($actor, '/v2/qual-questions/' . $this->q1 . '/reports'), 404, 'not_found');
        }
        $this->assertProblem($this->as($this->mgr, '/v2/qual-questions/2147000000/reports'), 404, 'not_found');
    }
}

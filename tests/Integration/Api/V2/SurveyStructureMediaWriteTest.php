<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W18WriteFixture.php';

use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;

/**
 * W-18.4: question moves, option lists, survey images (multipart POST through UploadReader::validateOnly) and the Markdown
 * preview. Run `php tools/api-spec/build.php` first. World: W18WriteFixture. Every upload test removes the files it made
 * (fixture cleanup by image id, plus the temp files it wrote, P3-19); every count is scoped to fixture survey ids.
 */
final class SurveyStructureMediaWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['surveys:write']];

    private W18WriteFixture $w;
    /** @var list<string> */
    private array $tmp = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W18WriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function req(string $method, string $path, ?array $body, ?int $actor, array $key = self::KEY): Response
    {
        return $this->call($method, $path, ['key' => $key] + ($body !== null ? ['body' => $body] : []) + ($actor !== null ? ['actor' => $actor] : []));
    }

    /**
     * A multipart POST the way PHP hands it to the kernel: the file in `$_FILES` form (a temp file), an empty raw body.
     *
     * @param array<string,string> $form
     */
    private function upload(string $path, string $bytes, ?int $actor, array $key = self::KEY, array $form = [], string $partName = 'file'): Response
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'w18up');
        $this->tmp[] = $tmp;
        file_put_contents($tmp, $bytes);
        $headers = ['x-ork-client' => $this->client, 'content-type' => 'multipart/form-data; boundary=w18test', 'content-length' => (string) strlen($bytes)];
        $headers['x-ork-key'] = $this->seedKey($key)['key'];
        if ($actor !== null) {
            $headers['authorization'] = 'Bearer ' . $this->sessions->seedSession($actor);
        }
        $files = [$partName => ['name' => 'x.bin', 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)]];
        $request = new Request('POST', $path, [], $headers, '', $files, '127.0.0.1', Request::newRequestId(), $form);
        \Ork\Api\Policy\PolicySupport::useFacts(null);
        $this->lastRequest = $request;
        try {
            return $this->kernel()->handle($request);
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ?')->execute([$request->requestId]);
        }
    }

    private static function png(int $w = 60, int $h = 40): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 40, 40));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    /** A JPEG with an APP1 "Exif" segment carrying a recognisable GPS marker right after the SOI. */
    private static function jpegWithExif(): string
    {
        $im = imagecreatetruecolor(60, 40);
        imagefilledrectangle($im, 0, 0, 59, 39, imagecolorallocate($im, 30, 160, 60));
        ob_start();
        imagejpeg($im, null, 90);
        $jpeg = (string) ob_get_clean();
        $payload = "Exif\0\0MM\0*\0\0\0\x08" . 'GPSLatitudeW18MARKER48.8584N' . str_repeat("\0", 8);

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    private function world(array $over = []): array
    {
        $w = $this->w;
        $sid = $w->survey($over);
        $p1 = $w->page($sid, 0);
        $p2 = $w->page($sid, 1);
        $q1 = $w->question($sid, $p1, 'single', 'Pick one', 0);
        $o1 = $w->option($q1, 'Yes', 0);
        $o2 = $w->option($q1, 'No', 1);
        $q2 = $w->question($sid, $p1, 'short_text', 'Why?', 1);
        $q3 = $w->question($sid, $p2, 'rating', 'Rate', 0);
        return ['survey' => $sid, 'p1' => $p1, 'p2' => $p2, 'q1' => $q1, 'o1' => $o1, 'o2' => $o2, 'q2' => $q2, 'q3' => $q3];
    }

    private function questionIds(int $pageId): array
    {
        $st = $this->pdo->prepare('SELECT question_id FROM ' . DB_PREFIX . 'survey_question WHERE page_id = ? ORDER BY sort_order, question_id');
        $st->execute([$pageId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    private function optionLabels(int $questionId, string $role = 'choice'): array
    {
        $st = $this->pdo->prepare('SELECT label FROM ' . DB_PREFIX . 'survey_option WHERE question_id = ? AND role = ? ORDER BY sort_order, option_id');
        $st->execute([$questionId, $role]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    private function activity(int $sid, string $action): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'survey_activity WHERE survey_id = ? AND action = ? ORDER BY activity_id');
        $st->execute([$sid, $action]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- boundary ---------------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $x = $this->world();
        $this->assertBoundary('moveSurveyQuestion', ['survey_question_id' => $x['q2']], ['survey_page_id' => $x['p2']]);
        $this->assertBoundary('setSurveyQuestionOptions', ['survey_question_id' => $x['q1'], 'option_role' => 'choice'], ['options' => [['option_id' => $x['o1'], 'label' => 'Yes']]]);
        $this->assertBoundary('createSurveyImage', ['survey_id' => $x['survey']]);
        $this->assertBoundary('deleteSurveyImage', ['survey_image_id' => $this->w->image($x['survey'])]);
        $this->assertBoundary('previewSurveyMarkdown', [], ['markdown' => 'hi']);
    }

    // ---- moves ------------------------------------------------------------------------------------------------------

    public function testAQuestionMovesToAnotherPageAtAPlace(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->req('POST', "/v2/survey-questions/{$x['q1']}/moves", ['survey_page_id' => $x['p2'], 'index' => 0], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyPage');
        $d = $this->json($r)['data'];
        $this->assertSame($x['p2'], $d['survey_page_id']);
        $this->assertSame([$x['q1'], $x['q3']], array_column($d['questions'], 'survey_question_id'));
        $this->assertSame([$x['q2']], $this->questionIds($x['p1']));
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
        // Within a page, and past the end puts it last.
        $this->assertSame(200, $this->req('POST', "/v2/survey-questions/{$x['q1']}/moves", ['survey_page_id' => $x['p2']], $w->kOfficer)->status);
        $this->assertSame([$x['q3'], $x['q1']], $this->questionIds($x['p2']));
    }

    public function testBadMovesChangeNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $url = "/v2/survey-questions/{$x['q1']}/moves";
        $r = $this->req('POST', $url, ['survey_page_id' => $other['p1']], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.survey_page_id', $this->json($r)['errors'][0]['field']);
        $this->assertProblem($this->req('POST', $url, ['survey_page_id' => 2147000000], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('POST', $url, ['survey_page_id' => $x['p2'], 'index' => -1], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('POST', $url, ['survey_page_id' => $x['p2']], $w->farOfficer), 404, 'not_found');
        $this->assertProblem($this->req('POST', "/v2/survey-questions/2147000000/moves", ['survey_page_id' => $x['p2']], $w->kOfficer), 404, 'not_found');
        $w->lock($x['survey']);
        $this->assertProblem($this->req('POST', $url, ['survey_page_id' => $x['p2']], $w->kOfficer), 409, 'conflict');
        $this->assertSame([$x['q1'], $x['q2']], $this->questionIds($x['p1']));
        $this->assertSame([$other['q1'], $other['q2']], $this->questionIds($other['p1']));
    }

    // ---- options ----------------------------------------------------------------------------------------------------

    public function testAnOptionListIsReplacedKeepingIdsAndDroppingTheRest(): void
    {
        $w = $this->w;
        $x = $this->world();
        $url = "/v2/survey-questions/{$x['q1']}/options/choice";
        $r = $this->req('PUT', $url, ['options' => [
            ['label' => 'Maybe'], ['option_id' => $x['o2'], 'label' => 'Nope', 'is_exclusive' => true], ['label' => 'Other', 'is_other' => true],
        ]], $w->kOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyOption', null);
        $d = $this->json($r)['data'];
        $this->assertSame(['Maybe', 'Nope', 'Other'], array_column($d, 'label'));
        $this->assertSame($x['o2'], $d[1]['option_id'], 'an option sent with its id keeps it');
        $this->assertTrue($d[1]['is_exclusive']);
        $this->assertTrue($d[2]['is_other']);
        $this->assertSame(['Maybe', 'Nope', 'Other'], $this->optionLabels($x['q1']));
        $this->assertNull($w->row('survey_option', 'option_id', $x['o1']), 'an option left out is deleted');
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'structure')[0]['mundane_id']);
        // The same options as the survey GET.
        $get = $this->json($this->req('GET', "/v2/surveys/{$x['survey']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data'];
        $this->assertSame($d, $get['pages'][0]['questions'][0]['options']);
    }

    public function testDroppingAnOptionClearsTheConditionWaitingOnIt(): void
    {
        $w = $this->w;
        $x = $this->world();
        $this->assertSame(200, $this->req('PATCH', "/v2/survey-questions/{$x['q2']}", ['show_if_question_id' => $x['q1'], 'show_if_option_id' => $x['o1']], $w->kOfficer)->status);
        $this->assertSame(200, $this->req('PUT', "/v2/survey-questions/{$x['q1']}/options/choice", ['options' => [['option_id' => $x['o2'], 'label' => 'No'], ['label' => 'Maybe']]], $w->kOfficer)->status);
        $this->assertNull($w->row('survey_question', 'question_id', $x['q2'])['show_if_question_id']);
    }

    public function testMatrixRowsAndColumnsAreSeparateRoles(): void
    {
        $w = $this->w;
        $x = $this->world();
        $m = $w->question($x['survey'], $x['p2'], 'matrix', 'Grid', 1);
        $this->assertSame(200, $this->req('PUT', "/v2/survey-questions/$m/options/row", ['options' => [['label' => 'Food'], ['label' => 'Fighting']]], $w->kOfficer)->status);
        $cols = $this->req('PUT', "/v2/survey-questions/$m/options/column", ['options' => [['label' => 'Poor', 'value_num' => 1], ['label' => 'Great', 'value_num' => 5.5]]], $w->kOfficer);
        $this->assertSame(200, $cols->status, (string) $cols->body);
        $this->assertEquals([1, 5.5], array_column($this->json($cols)['data'], 'value_num'));
        $this->assertSame(['Food', 'Fighting'], $this->optionLabels($m, 'row'));
        $this->assertSame(['Poor', 'Great'], $this->optionLabels($m, 'column'));
    }

    public function testBadOptionListsAre422OnTheirFieldAndChangeNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $other = $this->world();
        $url = "/v2/survey-questions/{$x['q1']}/options/choice";
        $field = fn (string $u, array $options): string => $this->json($this->req('PUT', $u, ['options' => $options], $w->kOfficer))['errors'][0]['field'] ?? '(none)';
        $this->assertSame('body.options[1].label', $field($url, [['label' => 'A'], ['label' => '   ']]));
        $this->assertSame('body.options[1].option_id', $field($url, [['label' => 'A'], ['option_id' => $other['o1'], 'label' => 'B']]));
        $this->assertSame('body.options[1].option_id', $field($url, [['option_id' => $x['o1'], 'label' => 'A'], ['option_id' => $x['o1'], 'label' => 'B']]));
        $this->assertSame('path.option_role', $field("/v2/survey-questions/{$x['q1']}/options/row", [['label' => 'A']]));
        $this->assertSame('path.option_role', $field("/v2/survey-questions/{$x['q2']}/options/choice", [['label' => 'A']]), 'a text question owns no options');
        $this->assertProblem($this->req('PUT', "/v2/survey-questions/{$x['q1']}/options/bogus", ['options' => [['label' => 'A']]], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PUT', $url, ['options' => []], $w->kOfficer), 422, 'validation_failed');
        // The domain's own minimum (a yes/no question keeps exactly two).
        $yn = $w->question($x['survey'], $x['p2'], 'yesno', 'Sure?', 2);
        $w->option($yn, 'Yes', 0);
        $w->option($yn, 'No', 1);
        $this->assertProblem($this->req('PUT', "/v2/survey-questions/$yn/options/choice", ['options' => [['label' => 'Yes']]], $w->kOfficer), 422, 'validation_failed');
        $this->assertSame(['Yes', 'No'], $this->optionLabels($x['q1']));
        $this->assertSame(['Yes', 'No'], $this->optionLabels($yn));
    }

    public function testAnOpenedSurveyTakesRelabelsButNotNewOptions(): void
    {
        $w = $this->w;
        $x = $this->world();
        $o3 = $w->option($x['q1'], 'Maybe', 2);
        $w->lock($x['survey']);
        $url = "/v2/survey-questions/{$x['q1']}/options/choice";
        $keep = [['option_id' => $x['o1'], 'label' => 'Absolutely'], ['option_id' => $x['o2'], 'label' => 'No'], ['option_id' => $o3, 'label' => 'Maybe']];
        $this->assertSame(200, $this->req('PUT', $url, ['options' => $keep], $w->kOfficer)->status);
        $this->assertProblem($this->req('PUT', $url, ['options' => array_merge($keep, [['label' => 'New']])], $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('PUT', $url, ['options' => array_slice($keep, 0, 2)], $w->kOfficer), 409, 'conflict');
        $this->assertProblem($this->req('PUT', $url, ['options' => array_reverse($keep)], $w->kOfficer), 409, 'conflict');
        $this->assertSame(['Absolutely', 'No', 'Maybe'], $this->optionLabels($x['q1']));
    }

    public function testAnotherSurveysQuestionOptionsAnswer404(): void
    {
        $w = $this->w;
        $x = $this->world();
        foreach ([$w->farOfficer, $w->stranger] as $who) {
            $this->assertProblem($this->req('PUT', "/v2/survey-questions/{$x['q1']}/options/choice", ['options' => [['label' => 'Hijack']]], $who), 404, 'not_found');
        }
        $this->assertProblem($this->req('PUT', '/v2/survey-questions/2147000000/options/choice', ['options' => [['label' => 'x']]], $w->kOfficer), 404, 'not_found');
        $this->assertSame(['Yes', 'No'], $this->optionLabels($x['q1']));
    }

    // ---- images -----------------------------------------------------------------------------------------------------

    public function testAnImageIsUploadedReEncodedAndServedFromDisk(): void
    {
        $w = $this->w;
        $x = $this->world();
        $r = $this->upload("/v2/surveys/{$x['survey']}/images", self::png(), $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyImage');
        $d = $this->json($r)['data'];
        $id = $d['survey_image_id'];
        $this->assertSame("/api/v2/survey-images/$id", $this->header($r, 'Location'));
        $this->assertSame([60, 40], [$d['width'], $d['height']]);
        $this->assertStringContainsString(sprintf('%06d-', $id), $d['url']);
        $files = $w->imageFiles($id);
        $this->assertNotEmpty($files, 'the master is on disk');
        foreach ($files as $f) {
            $this->assertNotFalse(getimagesize($f), 'a real image: ' . basename($f));
        }
        $this->assertSame((string) $x['survey'], (string) $w->row('survey_image', 'image_id', $id)['survey_id']);
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey_image', 'image_id', $id)['created_by']);
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'update')[0]['mundane_id']);
        // It shows in the survey GET beside the other images and is usable by the survey and a question.
        $get = $this->json($this->req('GET', "/v2/surveys/{$x['survey']}", null, $w->kOfficer, ['key_type' => 'secret', 'scopes' => ['surveys:read']]))['data'];
        $this->assertSame($d, $get['images'][0]);
        $this->assertSame(200, $this->req('PATCH', "/v2/surveys/{$x['survey']}", ['welcome_image_id' => $id], $w->kOfficer)->status);
        $this->assertSame($id, $this->json($this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['survey_image_id' => $id], $w->kOfficer))['data']['image']['survey_image_id']);
        // Deleting it clears every reference and removes the files.
        $this->assertSame(204, $this->req('DELETE', "/v2/survey-images/$id", null, $w->kOfficer)->status);
        $this->assertNull($w->row('survey_image', 'image_id', $id));
        $this->assertSame([], $w->imageFiles($id));
        $this->assertNull($w->row('survey', 'survey_id', $x['survey'])['welcome_image_id']);
        $this->assertNull($w->row('survey_question', 'question_id', $x['q1'])['image_id']);
    }

    public function testAJpegLosesItsExifAndGps(): void
    {
        $w = $this->w;
        $x = $this->world();
        $src = self::jpegWithExif();
        $this->assertStringContainsString('W18MARKER', $src);
        $r = $this->upload("/v2/surveys/{$x['survey']}/images", $src, $w->kOfficer);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['survey_image_id'];
        $files = $w->imageFiles($id);
        $this->assertNotEmpty($files);
        foreach ($files as $f) {
            $bytes = (string) file_get_contents($f);
            $this->assertStringNotContainsString('W18MARKER', $bytes, 'no EXIF or GPS survives the re-encode: ' . basename($f));
            $this->assertStringNotContainsString('Exif', substr($bytes, 0, 64));
        }
        $this->assertStringNotContainsString('W18MARKER', (string) $r->body);
    }

    public function testUploadLimitsAndTypes(): void
    {
        $w = $this->w;
        $x = $this->world();
        $url = "/v2/surveys/{$x['survey']}/images";
        $before = (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_image WHERE survey_id = ?', [$x['survey']]);
        $this->assertProblem($this->upload($url, str_repeat('x', 2000001), $w->kOfficer), 413, 'payload_too_large');
        $this->assertProblem($this->upload($url, self::png() . str_repeat("\0", 2000000), $w->kOfficer), 413, 'payload_too_large');
        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script><rect width="10" height="10"/></svg>';
        $this->assertProblem($this->upload($url, $svg, $w->kOfficer), 415, 'unsupported_media_type');
        $this->assertProblem($this->upload($url, 'GIF89a' . str_repeat("\0", 40), $w->kOfficer), 415, 'unsupported_media_type');
        $this->assertProblem($this->upload($url, 'just some text, not a picture', $w->kOfficer), 415, 'unsupported_media_type');
        $this->assertProblem($this->upload($url, self::png(), $w->kOfficer, self::KEY, [], 'picture'), 422, 'validation_failed');
        $this->assertProblem($this->upload($url, self::png(), $w->kOfficer, self::KEY, ['caption' => 'x']), 422, 'validation_failed');
        // A JSON body is not an upload.
        $this->assertProblem($this->req('POST', $url, ['file' => 'abc'], $w->kOfficer), 415, 'unsupported_media_type');
        $this->assertSame($before, (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_image WHERE survey_id = ?', [$x['survey']]));
    }

    public function testRefusedUploadsStoreNothing(): void
    {
        $w = $this->w;
        $x = $this->world();
        $count = fn (): int => (int) $w->value('SELECT COUNT(*) FROM ' . DB_PREFIX . 'survey_image WHERE survey_id = ?', [$x['survey']]);
        $this->assertProblem($this->upload("/v2/surveys/{$x['survey']}/images", self::png(), $w->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->upload("/v2/surveys/{$x['survey']}/images", self::png(), $w->stranger), 403, 'forbidden');
        $this->assertProblem($this->upload('/v2/surveys/2147000000/images', self::png(), $w->kOfficer), 404, 'not_found');
        $this->assertSame(0, $count());
        // The survey's budget of 40 images is 409, and nothing is stored.
        for ($i = 0; $i < 40; $i++) {
            $w->image($x['survey'], date('Y-m-d H:i:s'));
        }
        $this->assertProblem($this->upload("/v2/surveys/{$x['survey']}/images", self::png(), $w->kOfficer), 409, 'conflict');
        $this->assertSame(40, $count());
    }

    public function testImageDeletesAreScopedToTheSurveysManagers(): void
    {
        $w = $this->w;
        $x = $this->world();
        $img = $w->image($x['survey']);
        foreach ([$w->farOfficer, $w->stranger] as $who) {
            $this->assertProblem($this->req('DELETE', "/v2/survey-images/$img", null, $who), 404, 'not_found');
        }
        $this->assertProblem($this->req('DELETE', '/v2/survey-images/2147000000', null, $w->kOfficer), 404, 'not_found');
        $this->assertNotNull($w->row('survey_image', 'image_id', $img));
        $this->assertSame(204, $this->req('DELETE', "/v2/survey-images/$img", null, $w->kOfficer)->status);
    }

    // ---- markdown preview -------------------------------------------------------------------------------------------

    public function testTheMarkdownPreviewRendersSafelyForAnySignedInCaller(): void
    {
        $w = $this->w;
        $r = $this->req('POST', '/v2/survey-markdown-previews', ['markdown' => "## Welcome\n\n**bold** <script>alert(1)</script> ![pixel](https://example.test/p.gif)"], $w->stranger);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SurveyMarkdownPreview');
        $html = $this->json($r)['data']['html'];
        $this->assertStringContainsString('<h2>Welcome</h2>', $html);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('example.test', $html, 'a remote image never loads');
        $own = $this->json($this->req('POST', '/v2/survey-markdown-previews', ['markdown' => '![mine](' . HTTP_SURVEY_IMAGE . '000012-0123456789abcdef.png)'], $w->stranger))['data']['html'];
        $this->assertStringContainsString('<img', $own, 'a survey image is kept');
        $this->assertSame('', $this->json($this->req('POST', '/v2/survey-markdown-previews', ['markdown' => ''], $w->stranger))['data']['html']);
    }

    public function testTheMarkdownPreviewHasABodyLimit(): void
    {
        $w = $this->w;
        $r = $this->req('POST', '/v2/survey-markdown-previews', ['markdown' => str_repeat('a', 65600)], $w->stranger);
        $this->assertProblem($r, 413, 'payload_too_large');
        $this->assertProblem($this->req('POST', '/v2/survey-markdown-previews', ['markdown' => str_repeat('a', 20001)], $w->stranger), 422, 'validation_failed');
        $this->assertSame(200, $this->req('POST', '/v2/survey-markdown-previews', ['markdown' => str_repeat('a', 20000)], $w->stranger)->status);
    }

    public function testDeeplyNestedMarkdownIs422QuicklyEverywhereItIsAccepted(): void
    {
        $w = $this->w;
        $x = $this->world();
        $bomb = str_repeat('> ', 5000);
        $t = microtime(true);
        $r = $this->req('POST', '/v2/survey-markdown-previews', ['markdown' => $bomb], $w->stranger);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.markdown', $this->json($r)['errors'][0]['field']);
        $this->assertSame('too_deeply_nested', $this->json($r)['errors'][0]['code']);
        $this->assertLessThan(2.0, microtime(true) - $t, 'refused before the renderer runs');
        foreach (["> > > > > > > > > x", str_repeat("  ", 5) . '- - - - - x', "1. 1. 1. 1. 1. 1. 1. 1. 1. x"] as $deep) {
            $this->assertProblem($this->req('POST', '/v2/survey-markdown-previews', ['markdown' => $deep], $w->stranger), 422, 'validation_failed');
        }
        // Eight levels and ordinary prose still render.
        $this->assertSame(200, $this->req('POST', '/v2/survey-markdown-previews', ['markdown' => "> > > > > > > > fine\n\n- a\n  - b\n\n* * *\n\n**bold**"], $w->stranger)->status);
        // Every stored Markdown field refuses it, and nothing is stored.
        $this->assertProblem($this->req('PATCH', "/v2/surveys/{$x['survey']}", ['welcome_md' => $bomb], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/surveys/{$x['survey']}", ['thanks_md' => $bomb], $w->kOfficer), 422, 'validation_failed');
        $this->assertProblem($this->req('PATCH', "/v2/survey-pages/{$x['p1']}", ['description_md' => $bomb], $w->kOfficer), 422, 'validation_failed');
        $r = $this->req('PATCH', "/v2/survey-questions/{$x['q1']}", ['help_md' => $bomb], $w->kOfficer);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('body.help_md', $this->json($r)['errors'][0]['field']);
        $this->assertNull($w->row('survey', 'survey_id', $x['survey'])['welcome_md']);
        $this->assertNull($w->row('survey', 'survey_id', $x['survey'])['thanks_md']);
        $this->assertNull($w->row('survey_page', 'page_id', $x['p1'])['description_md']);
        $this->assertNull($w->row('survey_question', 'question_id', $x['q1'])['help_md']);
    }

    // ---- acting key -------------------------------------------------------------------------------------------------

    public function testAnActingKeyUploadsAndEditsAsItsOwner(): void
    {
        $w = $this->w;
        $x = $this->world();
        $key = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->kOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $r = $this->upload("/v2/surveys/{$x['survey']}/images", self::png(), null, $key);
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->json($r)['data']['survey_image_id'];
        $this->assertSame((string) $w->kOfficer, (string) $w->row('survey_image', 'image_id', $id)['created_by'], 'the owner is the uploader');
        $this->assertSame((string) $w->kOfficer, (string) $this->activity($x['survey'], 'update')[0]['mundane_id']);
        $this->assertSame(200, $this->req('POST', "/v2/survey-questions/{$x['q1']}/moves", ['survey_page_id' => $x['p2']], null, $key)->status);
        $audit = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $w->kOfficer, (string) $audit[0]['actor_mundane_id']);
        $this->assertSame('moveSurveyQuestion', $audit[0]['operation']);
        $far = ['key_type' => 'secret', 'scopes' => ['surveys:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $w->farOfficer, 'owner_confirmed_at' => gmdate('Y-m-d H:i:s')];
        $this->assertProblem($this->req('PUT', "/v2/survey-questions/{$x['q1']}/options/choice", ['options' => [['label' => 'x']]], null, $far), 404, 'not_found');
    }
}

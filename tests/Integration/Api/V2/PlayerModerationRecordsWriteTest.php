<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/PlayerModerationWriteFixture.php';

/**
 * W-02.2: PUT /players/{id}/waiver (JSON flag or multipart upload), PUT /players/{id}/classes/reconciled-credits,
 * POST /kingdoms/{id}/waiver-resets and /parks/{id}/waiver-resets. Every uploaded waiver file of a fixture player is
 * removed in tearDown (P3-19); counts are scoped to fixture ids.
 */
final class PlayerModerationRecordsWriteTest extends ApiTestCase
{
    private PlayerModerationWriteFixture $w;
    private bool $madeWaiverDir = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new PlayerModerationWriteFixture($this->pdo);
        if (!is_dir(DIR_WAIVERS)) {
            $this->madeWaiverDir = mkdir(DIR_WAIVERS, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            foreach ([$this->w->target, $this->w->stranger] as $id) {
                foreach (['jpg', 'png', 'pdf'] as $ext) {
                    $f = DIR_WAIVERS . sprintf('%06d', $id) . '.' . $ext;
                    if (is_file($f)) {
                        unlink($f);
                    }
                }
            }
            $this->w->cleanup();
            unset($this->w);
        }
        if ($this->madeWaiverDir && is_dir(DIR_WAIVERS) && count(scandir(DIR_WAIVERS)) === 2) {
            rmdir(DIR_WAIVERS);
        }
        parent::tearDown();
    }

    private function key(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['players:write']];
    }

    private function waiverJson(int $player, array $body, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', "/v2/players/$player/waiver", ['key' => $this->key(), 'actor' => $actor, 'body' => $body]);
    }

    /** A PUT multipart body with one `file` part. */
    private function waiverUpload(int $player, string $bytes, int $actor, string $partType = 'application/octet-stream'): \Ork\Api\Kernel\Response
    {
        $b = 'w02' . bin2hex(random_bytes(8));
        $body = "--$b\r\nContent-Disposition: form-data; name=\"file\"; filename=\"waiver.bin\"\r\nContent-Type: $partType\r\n\r\n"
            . $bytes . "\r\n--$b--\r\n";
        return $this->call('PUT', "/v2/players/$player/waiver", [
            'key' => $this->key(),
            'actor' => $actor,
            'body' => $body,
            'headers' => ['Content-Type' => "multipart/form-data; boundary=$b"],
        ]);
    }

    private static function png(): string
    {
        $im = imagecreatetruecolor(40, 30);
        imagefilledrectangle($im, 0, 0, 39, 29, imagecolorallocate($im, 200, 40, 40));
        ob_start();
        imagepng($im);
        return (string) ob_get_clean();
    }

    private static function pdf(int $padTo = 0): string
    {
        $pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n";
        if ($padTo > 0) {
            $pdf .= str_repeat('%' . str_repeat('x', 70) . "\n", (int) ceil(($padTo - strlen($pdf)) / 72));
        }
        return $pdf . "trailer << /Root 1 0 R >>\n%%EOF\n";
    }

    private function waiverFiles(int $player): array
    {
        return array_values(array_filter(['jpg', 'png', 'pdf'], fn (string $ext): bool => is_file(DIR_WAIVERS . sprintf('%06d', $player) . '.' . $ext)));
    }

    private function waivered(int $player): int
    {
        return (int) $this->w->column($player, 'waivered');
    }

    // -- boundary ------------------------------------------------------------------------------------------------

    public function testBoundaries(): void
    {
        $t = ['player_id' => $this->w->target];
        $this->assertBoundary('setPlayerWaiver', $t, ['waivered' => true]);
        $this->assertBoundary('setPlayerClassesReconciledCredits', $t, ['credits' => [['class_id' => 6, 'reconciled_credits' => 1]]]);
        $this->assertBoundary('resetKingdomWaivers', ['kingdom_id' => $this->w->kA], null, ['confirm' => 'true']);
        $this->assertBoundary('resetParkWaivers', ['park_id' => $this->w->parkA], null, ['confirm' => 'true']);
    }

    // -- waiver --------------------------------------------------------------------------------------------------

    public function testTheCheckboxSetsAndClearsTheFlag(): void
    {
        $r = $this->waiverJson($this->w->target, ['waivered' => true], $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['waivered' => true], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'PlayerWaiverState');
        $this->assertSame(1, $this->waivered($this->w->target));
        $this->assertSame([], $this->waiverFiles($this->w->target), 'no file without an upload');

        $r = $this->waiverJson($this->w->target, ['waivered' => false], $this->w->parkEdit);
        $this->assertSame(['waivered' => false], $this->json($r)['data'] ?? null, (string) $r->body);
        $this->assertSame(0, $this->waivered($this->w->target));
    }

    public function testJsonWithoutTheFlagIs422(): void
    {
        $r = $this->waiverJson($this->w->target, [], $this->w->parkEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.waivered'], array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->waiverJson($this->w->target, ['waivered' => 'yes'], $this->w->parkEdit), 422, 'validation_failed');
        $this->assertProblem($this->waiverJson($this->w->target, ['waivered' => true, 'waiver_url' => 'https://example.org/x.pdf'], $this->w->parkEdit), 422, 'validation_failed');
        $this->assertSame(0, $this->waivered($this->w->target));
    }

    public function testAnImageUploadIsReencodedStoredAndNeverReturned(): void
    {
        $r = $this->waiverUpload($this->w->target, self::png(), $this->w->parkEdit, 'image/png');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['waivered' => true], $this->json($r)['data'], 'the flag only: no URL, no path');
        foreach (['assets', 'url', '.jpg', '.png', '.pdf'] as $leak) {
            $this->assertStringNotContainsString($leak, strtolower((string) $r->body));
        }
        $this->assertSame(1, $this->waivered($this->w->target));
        $files = $this->waiverFiles($this->w->target);
        $this->assertCount(1, $files);
        $this->assertContains($files[0], ['jpg', 'png']);
        $this->assertSame($files[0], (string) $this->w->column($this->w->target, 'waiver_ext'));
        $this->assertNotEmpty($this->w->dangerAudit('Player', $this->w->target, 'Player::SetWaiver'), 'the domain audits the upload');
    }

    public function testAPdfIsStoredAsSent(): void
    {
        $pdf = self::pdf();
        $r = $this->waiverUpload($this->w->target, $pdf, $this->w->parkEdit, 'application/pdf');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['waivered' => true], $this->json($r)['data']);
        $this->assertSame('pdf', (string) $this->w->column($this->w->target, 'waiver_ext'));
        $this->assertSame($pdf, file_get_contents(DIR_WAIVERS . sprintf('%06d', $this->w->target) . '.pdf'));
    }

    public function testUploadRefusals(): void
    {
        // sniffed, not trusted: text labelled as a PDF is 415
        $this->assertProblem($this->waiverUpload($this->w->target, "just some text\n", $this->w->parkEdit, 'application/pdf'), 415, 'unsupported_media_type');
        // over the 348,000-byte cap but under the route's body limit: the reader's 413
        $this->assertProblem($this->waiverUpload($this->w->target, self::pdf(348100), $this->w->parkEdit), 413, 'payload_too_large');
        // over the route's body limit: the kernel's 413
        $this->assertProblem($this->waiverUpload($this->w->target, self::pdf(400000), $this->w->parkEdit), 413, 'payload_too_large');
        $this->assertSame(0, $this->waivered($this->w->target));
        $this->assertSame([], $this->waiverFiles($this->w->target));
    }

    public function testWaiverRefusals(): void
    {
        foreach ([$this->w->foreign, $this->w->stranger, $this->w->park2Create] as $actor) {
            $this->assertProblem($this->waiverJson($this->w->target, ['waivered' => true], $actor), 403, 'forbidden');
            $this->assertProblem($this->waiverUpload($this->w->target, self::pdf(), $actor), 403, 'forbidden');
        }
        $this->assertSame(0, $this->waivered($this->w->target));
        $this->assertSame([], $this->waiverFiles($this->w->target));

        $legend = $this->w->player($this->w->kA, $this->w->parkA, ['is_legend' => 1]);
        $this->assertProblem($this->waiverJson($legend, ['waivered' => true], $this->w->parkEdit), 403, 'forbidden');
        $this->assertSame(0, $this->waivered($legend));
        $this->assertProblem($this->waiverJson(2147000000, ['waivered' => true], $this->w->parkEdit), 404, 'not_found');
    }

    // -- reconciled credits --------------------------------------------------------------------------------------

    private function reconcile(int $player, array $credits, int $actor): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', "/v2/players/$player/classes/reconciled-credits", ['key' => $this->key(), 'actor' => $actor, 'body' => ['credits' => $credits]]);
    }

    private function reconciledRows(int $player): array
    {
        $st = $this->pdo->prepare('SELECT class_id, reconciled FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = ? ORDER BY class_id');
        $st->execute([$player]);
        return array_map(static fn (array $r): array => array_map('intval', $r), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private function twoClasses(): array
    {
        return array_map('intval', $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class WHERE active = 1 ORDER BY class_id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testOfficerSetsReconciledCredits(): void
    {
        [$c1, $c2] = $this->twoClasses();
        $r = $this->reconcile($this->w->target, [['class_id' => $c1, 'reconciled_credits' => 12], ['class_id' => $c2, 'reconciled_credits' => 0]], $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerReconciledCredit');
        $this->assertSame([['class_id' => $c1, 'reconciled_credits' => 12], ['class_id' => $c2, 'reconciled_credits' => 0]], $this->json($r)['data']);
        $this->assertSame(2, $this->json($r)['meta']['count']);
        $this->assertSame([['class_id' => $c1, 'reconciled' => 12], ['class_id' => $c2, 'reconciled' => 0]], $this->reconciledRows($this->w->target));

        // classes not listed keep their value
        $r = $this->reconcile($this->w->target, [['class_id' => $c2, 'reconciled_credits' => 9999]], $this->w->parkEdit);
        $this->assertSame([['class_id' => $c1, 'reconciled_credits' => 12], ['class_id' => $c2, 'reconciled_credits' => 9999]], $this->json($r)['data'] ?? null, (string) $r->body);
    }

    public function testReconciledCreditsInputRules(): void
    {
        [$c1] = $this->twoClasses();
        $r = $this->reconcile($this->w->target, [['class_id' => $c1, 'reconciled_credits' => 1], ['class_id' => 2147000000, 'reconciled_credits' => 1]], $this->w->parkEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.credits[1].class_id'], array_column($this->json($r)['errors'], 'field'));
        $r = $this->reconcile($this->w->target, [['class_id' => $c1, 'reconciled_credits' => 1], ['class_id' => $c1, 'reconciled_credits' => 2]], $this->w->parkEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.credits[1].class_id'], array_column($this->json($r)['errors'], 'field'));
        foreach ([[['class_id' => $c1, 'reconciled_credits' => 10000]], [['class_id' => $c1, 'reconciled_credits' => -1]], [], [['class_id' => $c1]]] as $bad) {
            $this->assertProblem($this->reconcile($this->w->target, $bad, $this->w->parkEdit), 422, 'validation_failed');
        }
        $this->assertSame([], $this->reconciledRows($this->w->target), 'nothing written');
    }

    public function testReconciledCreditsRefusals(): void
    {
        [$c1] = $this->twoClasses();
        foreach ([$this->w->foreign, $this->w->stranger] as $actor) {
            $this->assertProblem($this->reconcile($this->w->target, [['class_id' => $c1, 'reconciled_credits' => 5]], $actor), 403, 'forbidden');
        }
        $this->assertSame([], $this->reconciledRows($this->w->target));
        $this->assertProblem($this->reconcile(2147000000, [['class_id' => $c1, 'reconciled_credits' => 5]], $this->w->parkEdit), 404, 'not_found');
    }

    // -- waiver resets -------------------------------------------------------------------------------------------

    /** Waivers on: target and stranger (park A), park2Create (park A2), foreign (kingdom B), a Legend in park A. */
    private function seedWaivers(): int
    {
        $legend = $this->w->player($this->w->kA, $this->w->parkA, ['is_legend' => 1, 'waivered' => 1]);
        foreach ([$this->w->target, $this->w->stranger, $this->w->park2Create, $this->w->foreign] as $id) {
            $this->w->fx->updatePlayer($id, ['waivered' => 1]);
        }
        return $legend;
    }

    private function reset(string $org, int $id, int $actor, ?array $query = ['confirm' => 'true']): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/$org/$id/waiver-resets", ['key' => $this->key(), 'actor' => $actor] + ($query !== null ? ['query' => $query] : []));
    }

    public function testKingdomResetClearsTheKingdomOnly(): void
    {
        $legend = $this->seedWaivers();
        $r = $this->reset('kingdoms', $this->w->kA, $this->w->kingdomEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerWaiverReset');
        $this->assertSame(['waivers_reset' => 3], $this->json($r)['data']);
        foreach ([$this->w->target, $this->w->stranger, $this->w->park2Create] as $id) {
            $this->assertSame(0, $this->waivered($id));
        }
        $this->assertSame(1, $this->waivered($legend), 'Legends are never cleared');
        $this->assertSame(1, $this->waivered($this->w->foreign), 'another kingdom is untouched');
        $audit = $this->w->dangerAudit('Kingdom', $this->w->kA, 'Player::ResetWaivers');
        $this->assertCount(1, $audit);
        $this->assertSame($this->w->kingdomEdit, (int) $audit[0]['by_whom_id']);
    }

    public function testParkResetClearsTheParkOnly(): void
    {
        $this->seedWaivers();
        $r = $this->reset('parks', $this->w->parkA, $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['waivers_reset' => 2], $this->json($r)['data']);
        $this->assertSame(0, $this->waivered($this->w->target));
        $this->assertSame(1, $this->waivered($this->w->park2Create), 'the other park of the kingdom is untouched');
        $this->assertSame([], $this->w->dangerAudit('Kingdom', $this->w->kA, 'Player::ResetWaivers'), 'the kingdom was not the scope');
        $this->assertCount(1, $this->w->dangerAudit('Park', $this->w->parkA, 'Player::ResetWaivers'));
    }

    public function testResetsNeedConfirm(): void
    {
        $this->seedWaivers();
        foreach ([null, ['confirm' => 'false']] as $q) {
            $r = $this->reset('kingdoms', $this->w->kA, $this->w->kingdomEdit, $q);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame(['query.confirm'], array_column($this->json($r)['errors'], 'field'));
            $this->assertProblem($this->reset('parks', $this->w->parkA, $this->w->parkEdit, $q), 422, 'validation_failed');
        }
        $this->assertSame(1, $this->waivered($this->w->target));
    }

    public function testResetRefusals(): void
    {
        $this->seedWaivers();
        // a park officer may not clear the whole kingdom (P3-13); a foreign officer neither scope
        $this->assertProblem($this->reset('kingdoms', $this->w->kA, $this->w->parkCreate), 403, 'forbidden');
        $this->assertProblem($this->reset('kingdoms', $this->w->kA, $this->w->foreign), 403, 'forbidden');
        $this->assertProblem($this->reset('parks', $this->w->parkA, $this->w->foreign), 403, 'forbidden');
        $this->assertProblem($this->reset('parks', $this->w->parkA, $this->w->park2Create), 403, 'forbidden');
        $this->assertProblem($this->reset('parks', $this->w->parkA, $this->w->stranger), 403, 'forbidden');
        foreach ([$this->w->target, $this->w->stranger, $this->w->park2Create] as $id) {
            $this->assertSame(1, $this->waivered($id));
        }
        $this->assertProblem($this->reset('parks', 2147000000, $this->w->parkEdit), 404, 'not_found');
        $this->assertProblem($this->reset('kingdoms', 2147000000, $this->w->kingdomEdit), 404, 'not_found');
    }
}

<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Quick add (battlegame-quick.js toDoc): the server accepts every document it makes and finds nothing missing for sharing.
 * tests/js/battlegame-quick.test.js holds quick-docs.json to toDoc.
 */
final class BattleGameQuickDocTest extends TestCase
{
    public function testEveryQuickDocumentValidatesAndCanBeShared(): void
    {
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/battlegames/quick-docs.json'), true);
        $this->assertGreaterThanOrEqual(116, count($rows));
        foreach ($rows as $row) {
            $tag = (string) json_encode($row['answers']);
            $doc = $row['doc'];
            $r = BattleGameCatalog::validateDocument($doc, []);
            $this->assertSame([], $r['errors'], $tag);
            foreach ($doc['core'] as $key => $value) {
                $this->assertArrayHasKey($key, $r['doc']['core'], "$key $tag");
                $this->assertSame($value, $r['doc']['core'][$key], "$key $tag");
            }
            $this->assertCount(count($doc['objectives']), $r['doc']['objectives'], $tag);
            $this->assertCount(count($doc['teams']), $r['doc']['teams'], $tag);
            // Nothing the answers did not say is filled in: a null setting stays null.
            foreach ($doc['objectives'][0]['params'] as $key => $value) {
                $this->assertSame($value, $r['doc']['objectives'][0]['params'][$key], "$key $tag");
            }
            foreach ($r['doc']['objectives'][0]['params'] as $key => $value) {
                $this->assertContains($value, [null, '', $doc['objectives'][0]['params'][$key] ?? null], "$key $tag");
            }
            $this->assertSame([], BattleGame::shareProblems($r['doc']), $tag);
        }
    }
}

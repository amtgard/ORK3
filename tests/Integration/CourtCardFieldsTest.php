<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Court Cards read three fields off every court line that nothing else on the planner
 * needed: the recipient's home park in full, their pronouns as a herald says them,
 * and their pronunciation guide. getCourtAwards() supplies them.
 */
final class CourtCardFieldsTest extends TestCase
{
    private CourtFixture $fixture;
    private Court $court;
    private PDO $pdo;
    /** @var list<int> */
    private array $designRows = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fixture = CourtFixture::create();
        $this->pdo = $this->fixture->pdo();
        $this->court = new Court();
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            foreach ($this->designRows as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$id]);
            }
            $this->fixture->cleanup();
        }
    }

    /** @return array<int, array{subject:string, object:string}> two distinct pronoun rows */
    private function twoPronouns(): array
    {
        $rows = $this->pdo->query(
            "SELECT pronoun_id, subject, object FROM " . DB_PREFIX . "pronoun
              WHERE subject <> '' AND object <> '' ORDER BY pronoun_id LIMIT 2"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) {
            $this->markTestSkipped('ork_pronoun needs two rows.');
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['pronoun_id']] = ['subject' => $r['subject'], 'object' => $r['object']];
        }

        return $out;
    }

    private function lineFor(int $courtId, int $mundaneId): array
    {
        foreach ($this->court->getCourtAwards($courtId) as $line) {
            if ((int) $line['MundaneId'] === $mundaneId) {
                return $line;
            }
        }
        $this->fail('The court line is missing.');
    }

    public function testALineCarriesHomeParkPronounsAndPronunciation(): void
    {
        $kid  = $this->fixture->firstKingdomId();
        $pid  = $this->fixture->firstParkId($kid);
        $who  = $this->fixture->createPlayer('card', $kid, $pid);
        $mid  = (int) $who['mundane_id'];
        $pron = $this->twoPronouns();
        $one  = array_key_first($pron);

        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "mundane SET pronoun_id = ?, pronoun_custom = '' WHERE mundane_id = ?")
            ->execute([$one, $mid]);
        $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . 'mundane_design (mundane_id, pronunciation_guide) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE pronunciation_guide = VALUES(pronunciation_guide)'
        )->execute([$mid, 'veh-ree-lah']);
        $this->designRows[] = $mid;

        $courtId = $this->fixture->createCourt(['kingdom_id' => $kid]);
        $this->fixture->createAward($courtId, $mid);

        $parkName = (string) $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $pid)->fetchColumn();
        $line = $this->lineFor($courtId, $mid);

        $this->assertSame($parkName, $line['ParkName']);
        $this->assertSame($pron[$one]['subject'] . '/' . $pron[$one]['object'], $line['Pronouns']);
        $this->assertSame('veh-ree-lah', $line['Pronunciation']);

        // The kind By Type sorts on and the Type column labels: always one the award
        // dropdowns know, or one of the two custom entries.
        $this->assertContains(
            $line['AwardGroup'],
            array_merge(Award::OptionGroupOrder(), ['Custom Award', 'Custom Title'])
        );
    }

    /** Several chosen sets read as their subjects ("she/they"); none reads as ''. */
    public function testCustomPronounsListEachSubjectAndNoneIsBlank(): void
    {
        $kid  = $this->fixture->firstKingdomId();
        $pron = $this->twoPronouns();
        [$a, $b] = array_keys($pron);

        $several = $this->fixture->createPlayer('several', $kid);
        $none    = $this->fixture->createPlayer('none', $kid);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET pronoun_id = 0, pronoun_custom = ? WHERE mundane_id = ?')
            ->execute([json_encode(['s' => [(string) $a, (string) $b], 'o' => [(string) $a, (string) $b]]), $several['mundane_id']]);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . "mundane SET pronoun_id = 0, pronoun_custom = '' WHERE mundane_id = ?")
            ->execute([$none['mundane_id']]);

        $courtId = $this->fixture->createCourt(['kingdom_id' => $kid]);
        $this->fixture->createAward($courtId, (int) $several['mundane_id']);
        $this->fixture->createAward($courtId, (int) $none['mundane_id']);

        $this->assertSame(
            $pron[$a]['subject'] . '/' . $pron[$b]['subject'],
            $this->lineFor($courtId, (int) $several['mundane_id'])['Pronouns']
        );
        $this->assertSame('', $this->lineFor($courtId, (int) $none['mundane_id'])['Pronouns']);
        $this->assertSame('', $this->lineFor($courtId, (int) $none['mundane_id'])['Pronunciation']);
    }
}

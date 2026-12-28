<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Marketing Planner starter captions. Pure: no DB. The promise under test:
 * whatever is known, a caption never shows a gap, a bracket or an invented fact.
 */
final class ImpPlanIdeaTest extends TestCase
{
    private static function facts(): array
    {
        return ImpPlanIdea::eventFacts('Harvest Quest', '2027-01-15 18:00:00', '2027-01-17 12:00:00', 'at', 'Camp Oak', 12.0, 'https://ork.example/e/1') + [
            'meet' => 'Park day', 'meet_lc' => 'park day', 'meet_day' => 'Saturday', 'meet_date' => 'Saturday, January 23',
            'meet_info' => 'Saturday, January 23 at noon, at 1300 Campus Dr, Catonsville', 'group' => 'Dragon Park',
        ];
    }

    public function testFillDropsWhatItDoesNotKnow(): void
    {
        $p = "{event} is {event_when}[ {event_where}].\n\nCost: {price}\n\nDetails: {url}\nSee you there.";
        $this->assertSame("Feast is Saturday at Camp Oak.\n\nCost: $5\n\nDetails: http://x\nSee you there.",
            ImpPlanIdea::fill($p, ['event' => 'Feast', 'event_when' => 'Saturday', 'event_where' => 'at Camp Oak', 'price' => '$5', 'url' => 'http://x']));
        $this->assertSame("Feast is Saturday.\n\nSee you there.", ImpPlanIdea::fill($p, ['event' => 'Feast', 'event_when' => 'Saturday']));
        $this->assertSame('Say {hi} [now]', ImpPlanIdea::fill('Say {event}', ['event' => '{hi} [now]']), 'a fact is never read as a pattern');
    }

    public function testEveryIdeaReadsCleanWithAllFactsAndWithAsFewAsItAllows(): void
    {
        $all = self::facts();
        $listed = ImpPlanIdea::listing($all);
        $this->assertCount(count(ImpPlanIdea::IDEAS), $listed);
        $this->assertGreaterThanOrEqual(20, count($listed));
        foreach (ImpPlanIdea::IDEAS as $idea) {
            $this->assertArrayHasKey($idea['group'], ImpPlanIdea::GROUPS);
            $few = array_intersect_key($all, array_flip($idea['needs']));
            foreach ([$all, $few] as $facts) {
                $one = array_column(ImpPlanIdea::listing($facts), null, 'Key')[$idea['key']] ?? null;
                $this->assertNotNull($one, $idea['key']);
                foreach (['Title', 'Caption', 'Tip', 'Label'] as $f) {
                    $this->assertNotSame('', $one[$f], $idea['key'] . ' ' . $f);
                    $this->assertDoesNotMatchRegularExpression('/[{}\[\]]|  | [.,!?]|\n{3}|—/u', $one[$f], $idea['key'] . ' ' . $f);
                }
            }
        }
        $keys = array_column(ImpPlanIdea::IDEAS, 'key');
        $this->assertSame($keys, array_unique($keys));
    }

    public function testAnIdeaIsLeftOutWithoutTheFactsItNeeds(): void
    {
        $keys = array_column(ImpPlanIdea::listing(['group' => 'Amtgard']), 'Key');
        $this->assertNotContains('event_announce', $keys);
        $this->assertNotContains('meet_next', $keys);
        $this->assertContains('new_what', $keys);
    }

    public function testEveryTimelineItemHasWords(): void
    {
        foreach (ImpPlanTemplate::TEMPLATES as $name => $rows) {
            foreach ($rows as $row) {
                if ($name === 'parkday') {
                    continue;
                }
                $text = $row['type'] === 'social'
                    ? ImpPlanIdea::timelineCaption($row['key'], self::facts())
                    : ImpPlanIdea::timelineNotes($row['key'], self::facts());
                $this->assertNotSame('', $text, $row['key']);
                $this->assertDoesNotMatchRegularExpression('/[{}\[\]]/', $text, $row['key']);
            }
        }
        $this->assertSame('', ImpPlanIdea::timelineCaption('prev.12', self::facts()));
    }

    public function testParkdayPostsTakeTurns(): void
    {
        $four = array_map(static fn (int $t): string => ImpPlanIdea::parkdayCaption($t, self::facts()), [0, 1, 2, 3]);
        $this->assertCount(4, array_unique($four));
        $this->assertSame($four[0], ImpPlanIdea::parkdayCaption(4, self::facts()));
        $online = ['meet' => 'Arts day', 'online' => '1', 'meet_info' => 'Wednesday, January 6 at 7 PM, online'] + self::facts();
        for ($t = 0; $t < 6; $t++) {
            $this->assertStringNotContainsString('first day', ImpPlanIdea::parkdayCaption($t, $online));
        }
    }

    public function testEventFactsAndLabels(): void
    {
        $f = self::facts();
        $this->assertSame('Friday, January 15 to Sunday, January 17', $f['event_when']);
        $this->assertSame('', $f['event_time'], 'a weekend event has no one start time');
        $this->assertSame('Friday, January 15 to Sunday, January 17 at Camp Oak', $f['event_info']);
        $this->assertSame('$12', $f['price']);
        $day = ImpPlanIdea::eventFacts('Feast', '2027-01-16 10:30:00', '2027-01-16 18:00:00', 'in', 'Catonsville, MD', 0.0, '');
        $this->assertSame('Saturday, January 16 at 10:30 AM, in Catonsville, MD', $day['event_info']);
        $this->assertSame('', $day['price'], 'no price is not the same as free');
        $this->assertSame(['7 PM', 'noon', '', '9:05 AM', ''], array_map([ImpPlanIdea::class, 'timeLabel'], ['19:00:00', '12:00', '00:00:00', '09:05', 'soon']));
    }

    public function testBrandHashtags(): void
    {
        $brand = [['tag' => 'Amtgard', 'required' => true], ['tag' => '#DragonPark', 'required' => true], ['tag' => 'LARP', 'required' => false], ['tag' => 'Foam', 'required' => false]];
        $tags = ImpPlanIdea::brandTags($brand);
        $this->assertSame(['Amtgard', 'DragonPark', 'LARP'], $tags);
        $cap = ImpPlanIdea::timelineCaption('day.4', self::facts(), $tags);
        $this->assertStringEndsWith("\n\n#Amtgard #DragonPark #LARP", $cap);
    }
}

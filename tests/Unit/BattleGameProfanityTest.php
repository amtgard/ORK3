<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** BattleGame::profanityErrors: the short text a shared game shows and the pitch reads aloud. */
final class BattleGameProfanityTest extends TestCase
{
    private static function bad(): string
    {
        foreach (['fuck', 'shit', 'bitch', 'cunt', 'asshole'] as $w) {
            if ((new ProfanityFilter())->firstMatch($w) !== null) {
                return $w;
            }
        }
        self::markTestSkipped('The profanity list knows none of the probe words.');
    }

    public function testCleanDocumentHasNoErrors(): void
    {
        $doc = ['core' => ['title' => 'Ring the Bell'], 'zones' => [['name' => 'Base', 'effect' => 'Safe']], 'restrictions' => [['subject' => 'Archery']],
            'objectives' => [['type' => 'vip_assassination', 'params' => ['vip_role' => 'Captain']]], 'teams' => [['name' => 'Red', 'note' => 'ok']], 'roles' => [['name' => 'Scout', 'note' => 'fast']]];
        $this->assertSame([], BattleGame::profanityErrors($doc));
    }

    public function testZoneEffectRestrictionSubjectAndNotesAreScanned(): void
    {
        $w   = self::bad();
        $doc = [
            'zones'        => [['name' => 'Base', 'effect' => "Hit by $w"]],
            'restrictions' => [['subject' => "no $w"]],
            'teams'        => [['name' => 'Red', 'note' => "the $w team"]],
            'roles'        => [['name' => 'Scout', 'note' => "a $w"]],
        ];
        $e = BattleGame::profanityErrors($doc);
        $keys = array_keys($e);
        sort($keys);
        $this->assertSame(['restrictions.0.subject', 'roles.0.note', 'teams.0.note', 'zones.0.effect'], $keys);
        $this->assertSame(ProfanityFilter::ERROR_MESSAGE, $e['zones.0.effect']);
    }

    public function testOnlyTextParamsOfAnObjectiveAreScanned(): void
    {
        $w = self::bad();
        $doc = ['objectives' => [
            ['type' => 'vip_assassination', 'params' => ['vip_role' => $w, 'ends_when' => 'vip_killed_once']],
            ['type' => 'capture_flag', 'params' => ['carrier_rule' => "no $w", 'captures_to_win' => 3]],
            ['type' => 'control_points', 'params' => (object) ['capture_by' => "chant $w"]],
            ['type' => 'elimination', 'params' => ['scope' => $w]],
        ]];
        $e = BattleGame::profanityErrors($doc);
        $this->assertSame(['objectives.0.params.vip_role', 'objectives.1.params.carrier_rule', 'objectives.2.params.capture_by'], array_keys($e));
    }

    public function testMarkdownIsStillNotScanned(): void
    {
        $this->assertSame([], BattleGame::profanityErrors(['core' => ['rules_md' => self::bad(), 'reeve_md' => self::bad()]]));
    }
}

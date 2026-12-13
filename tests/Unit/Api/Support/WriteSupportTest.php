<?php

declare(strict_types=1);

use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\V2\Support\WriteSupport;
use PHPUnit\Framework\TestCase;

/** The shared write helpers (W-00.2, P3-08): every write task calls these instead of a private copy. */
final class WriteSupportTest extends TestCase
{
    private static function request(array $headers = [], array $query = []): Request
    {
        $r = new Request('PATCH', '/v2/x', [], $headers, '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $r->input = ['query' => $query, 'body' => []];
        return $r;
    }

    /** @return array{0:int,1:string,2:list<array>} status, code, errors */
    private static function problem(callable $fn): array
    {
        try {
            $fn();
        } catch (Problem $p) {
            return [$p->status, $p->errorCode, $p->errors];
        }
        return [0, '', []];
    }

    // ---- exactlyOne / bothOrNeither ------------------------------------------------------

    public function testExactlyOneReturnsTheKeyGiven(): void
    {
        $this->assertSame('park_id', WriteSupport::exactlyOne(['park_id' => 3, 'name' => 'x'], ['kingdom_id', 'park_id']));
        $this->assertSame('kingdom_id', WriteSupport::exactlyOne(['kingdom_id' => 0], ['kingdom_id', 'park_id']), 'zero is a value; range is the schema\'s job');
        $this->assertSame('park_id', WriteSupport::exactlyOne(['kingdom_id' => null, 'park_id' => 2], ['kingdom_id', 'park_id']), 'null counts as absent');
    }

    public function testExactlyOneNoneIsRequiredOnTheFirstKey(): void
    {
        [$status, $code, $errors] = self::problem(fn () => WriteSupport::exactlyOne(['name' => 'x'], ['kingdom_id', 'park_id']));
        $this->assertSame([422, 'validation_failed'], [$status, $code]);
        $this->assertSame('body.kingdom_id', $errors[0]['field']);
        $this->assertSame('required', $errors[0]['code']);
        $this->assertStringContainsString('`kingdom_id`, `park_id`', $errors[0]['message']);
    }

    public function testExactlyOneTwoIsConflictOnTheSecondGiven(): void
    {
        [$status, $code, $errors] = self::problem(fn () => WriteSupport::exactlyOne(['c' => 1, 'a' => 1, 'b' => 2], ['a', 'b', 'c']));
        $this->assertSame([422, 'validation_failed'], [$status, $code]);
        $this->assertSame(['field' => 'body.b', 'code' => 'conflict'], array_intersect_key($errors[0], ['field' => 1, 'code' => 1]), 'key order, not body order');
    }

    public function testExactlyOneNeedsTwoKeys(): void
    {
        $this->expectException(LogicException::class);
        WriteSupport::exactlyOne([], ['a']);
    }

    public function testBothOrNeither(): void
    {
        $this->assertFalse(WriteSupport::bothOrNeither([], ['grantor_type', 'grantor_id']));
        $this->assertFalse(WriteSupport::bothOrNeither(['grantor_type' => null, 'grantor_id' => null], ['grantor_type', 'grantor_id']));
        $this->assertTrue(WriteSupport::bothOrNeither(['grantor_type' => 'park', 'grantor_id' => 4], ['grantor_type', 'grantor_id']));
        [$status, , $errors] = self::problem(fn () => WriteSupport::bothOrNeither(['grantor_id' => 4], ['grantor_type', 'grantor_id']));
        $this->assertSame(422, $status);
        $this->assertSame(['body.grantor_type', 'required'], [$errors[0]['field'], $errors[0]['code']], 'the missing half is named');
        [, , $errors] = self::problem(fn () => WriteSupport::bothOrNeither(['grantor_type' => 'park'], ['grantor_type', 'grantor_id']));
        $this->assertSame('body.grantor_id', $errors[0]['field']);
    }

    // ---- requireConfirm ------------------------------------------------------------------

    public function testRequireConfirm(): void
    {
        WriteSupport::requireConfirm(self::request(query: ['confirm' => true]));
        WriteSupport::requireConfirm(self::request(query: ['confirm' => 'true']));
        foreach ([[], ['confirm' => false], ['confirm' => 'false'], ['confirm' => '1'], ['confirm' => 1], ['confirm' => 'TRUE ']] as $q) {
            [$status, $code, $errors] = self::problem(fn () => WriteSupport::requireConfirm(self::request(query: $q)));
            $this->assertSame([422, 'validation_failed', 'query.confirm', 'required'], [$status, $code, $errors[0]['field'] ?? '', $errors[0]['code'] ?? ''], json_encode($q));
        }
    }

    public function testRequireConfirmReadsOnlyValidatedInput(): void
    {
        $r = new Request('DELETE', '/v2/x', ['confirm' => 'true'], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        [$status] = self::problem(fn () => WriteSupport::requireConfirm($r));
        $this->assertSame(422, $status, 'a raw query value the route never declared does not count');
    }

    // ---- ifMatch -------------------------------------------------------------------------

    public function testIfMatchPassesOnTheCurrentTagQuotedOrBare(): void
    {
        WriteSupport::ifMatch(self::request(['if-match' => '"rv-4"']), '"rv-4"');
        WriteSupport::ifMatch(self::request(['if-match' => '"rv-4"']), 'rv-4');
        WriteSupport::ifMatch(self::request(['if-match' => '"rv-3", "rv-4"']), 'rv-4');
        WriteSupport::ifMatch(self::request(['if-match' => '*']), 'rv-4');
        WriteSupport::ifMatch(self::request(['if-match' => '"2026-11-30 12:04:05"']), '2026-11-30 12:04:05');
        $this->addToAssertionCount(5);
    }

    public function testIfMatchStaleOrWeakIs412(): void
    {
        foreach (['"rv-3"', 'W/"rv-4"', 'rv-4', '"rv-40"', '""'] as $h) {
            [$status, $code] = self::problem(fn () => WriteSupport::ifMatch(self::request(['if-match' => $h]), 'rv-4'));
            $this->assertSame([412, 'stale_resource'], [$status, $code], $h);
        }
    }

    public function testIfMatchMissingIs428(): void
    {
        [$status, $code] = self::problem(fn () => WriteSupport::ifMatch(self::request(), 'rv-4'));
        $this->assertSame([428, 'precondition_required'], [$status, $code]);
        [$status] = self::problem(fn () => WriteSupport::ifMatch(self::request(['if-match' => '  ']), 'rv-4'));
        $this->assertSame(428, $status);
    }

    public function testIfMatchAnEmptyCurrentTagNeverMatches(): void
    {
        [$status] = self::problem(fn () => WriteSupport::ifMatch(self::request(['if-match' => '*']), ''));
        $this->assertSame(412, $status, 'a row without a version cannot be matched, not even by *');
    }

    // ---- parseRv / parseQuotedTime -------------------------------------------------------

    public function testParseRv(): void
    {
        $this->assertSame(42, WriteSupport::parseRv('"rv-42"'));
        $this->assertSame(42, WriteSupport::parseRv('rv-42'));
        $this->assertSame(0, WriteSupport::parseRv(' "rv-0" '));
        $this->assertSame(4294967295, WriteSupport::parseRv('"rv-4294967295"'));
        foreach (['', 'rv-', '"rv-"', 'W/"rv-4"', '"rv-4', 'rv-4"', 'rv--4', 'rv-4x', 'RV-4', '"rv-12345678901"', 'rv-1.5', '"rv-4", "rv-5"', "rv-4\n"] as $bad) {
            $this->assertNull(WriteSupport::parseRv($bad), json_encode($bad));
        }
    }

    public function testParseQuotedTime(): void
    {
        $this->assertSame('2026-11-30 12:04:05', WriteSupport::parseQuotedTime('"2026-11-30 12:04:05"'));
        $this->assertSame('2026-11-30 12:04:05', WriteSupport::parseQuotedTime('2026-11-30 12:04:05'));
        $this->assertSame('2026-11-30 12:04:05', WriteSupport::parseQuotedTime('"2026-11-30T12:04:05"'), 'the T form is normalised to the domain\'s space form');
        foreach (['', '""', '"2026-02-30 12:00:00"', '"2026-11-30 24:00:00"', '"2026-11-30 12:60:00"', '"2026-11-30"', 'W/"2026-11-30 12:04:05"',
            '"2026-11-30 12:04:05.123"', '"2026-11-30 12:04:05+01:00"', '"0000-00-00 00:00:00"', '"2026-11-30 12:04:05', "\"2026-11-30 12:04:05\"\n"] as $bad) {
            $this->assertNull(WriteSupport::parseQuotedTime($bad), json_encode($bad));
        }
    }

    // ---- fieldTiers ----------------------------------------------------------------------

    public function testFieldTiersPassesWhenEveryTierIsHeld(): void
    {
        $asked = [];
        $holds = function (string $tier) use (&$asked): bool {
            $asked[] = $tier;
            return in_array($tier, ['self', 'officer'], true);
        };
        WriteSupport::fieldTiers(['persona' => 'x', 'email' => 'y', 'given_name' => 'z'], ['persona' => 'self', 'email' => 'officer', 'given_name' => 'officer', 'restricted' => 'admin'], $holds);
        $this->assertSame(['self', 'officer'], $asked, 'each tier is asked once; tiers of absent fields are not asked');
    }

    public function testFieldTiersRefusesTheFirstFieldAboveTheTierInMapOrder(): void
    {
        $holds = fn (string $tier): bool => $tier === 'self';
        [$status, $code, $errors] = self::problem(fn () => WriteSupport::fieldTiers(
            ['email' => 'y', 'persona' => 'x', 'active' => true],
            ['persona' => 'self', 'active' => 'officer', 'email' => 'officer'],
            $holds
        ));
        $this->assertSame([403, 'forbidden'], [$status, $code]);
        $this->assertSame(['body.active', 'forbidden'], [$errors[0]['field'], $errors[0]['code']], 'map order decides, not the client\'s body order');
        $this->assertCount(1, $errors);
    }

    public function testFieldTiersCountsANullValueAsSent(): void
    {
        [$status] = self::problem(fn () => WriteSupport::fieldTiers(['email' => null], ['email' => 'officer'], fn (string $t): bool => false));
        $this->assertSame(403, $status, 'null clears the field, which is a change');
    }

    public function testFieldTiersNullTierMeansTheRoutePolicyIsEnough(): void
    {
        $asked = [];
        WriteSupport::fieldTiers(['address' => 'x'], ['address' => null, 'name' => 'kingdom'], function (string $t) use (&$asked): bool {
            $asked[] = $t;
            return false;
        });
        $this->assertSame([], $asked);
    }

    public function testFieldTiersRejectsAnUntieredBodyKey(): void
    {
        $this->expectException(LogicException::class);
        WriteSupport::fieldTiers(['persona' => 'x', 'surprise' => 1], ['persona' => 'self'], fn (string $t): bool => true);
    }

    public function testFieldTiersTreatsANonTrueAnswerAsRefusal(): void
    {
        [$status] = self::problem(fn () => WriteSupport::fieldTiers(['email' => 'y'], ['email' => 'officer'], fn (string $t) => 1));
        $this->assertSame(403, $status, 'only a strict true holds a tier');
    }
}

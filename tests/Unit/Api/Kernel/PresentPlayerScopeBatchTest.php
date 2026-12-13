<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Kernel;

use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Middleware\Present;
use Ork\Api\Kernel\Presenter;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Kernel\Result;
use Ork\Api\Kernel\Subject;
use Ork\Api\Policy\PolicySupport;
use PHPUnit\Framework\TestCase;

/**
 * H-08: a collection of player subjects reads every player's rule facts in one batch (`player_scopes`) instead of
 * one `player_scope` query per item (the N+1 that cost listParkAttendance ~60 ms for 361 rows on the mirror). The
 * output must be the same as the per-item path, which still serves a facts object without the batch method.
 */
final class PresentPlayerScopeBatchTest extends TestCase
{
    private const SCOPES = [
        11 => ['park_id' => 1, 'kingdom_id' => 2, 'restricted' => false, 'is_legend' => false, 'show_given' => true, 'show_surname' => false, 'show_email' => false],
        12 => ['park_id' => 1, 'kingdom_id' => 2, 'restricted' => false, 'is_legend' => false, 'show_given' => false, 'show_surname' => true, 'show_email' => false],
        13 => ['park_id' => 3, 'kingdom_id' => 2, 'restricted' => true, 'is_legend' => false, 'show_given' => true, 'show_surname' => true, 'show_email' => true],
    ];

    protected function tearDown(): void
    {
        PolicySupport::useFacts(null);
    }

    private static function facts(bool $batch): object
    {
        $single = new class (self::SCOPES) {
            public array $singleCalls = [];
            public array $batchCalls = [];

            public function __construct(private readonly array $scopes)
            {
            }

            public function player_scope(int $id): ?array
            {
                $this->singleCalls[] = $id;
                return $this->scopes[$id] ?? null;
            }
        };
        if (!$batch) {
            return $single;
        }
        return new class (self::SCOPES) {
            public array $singleCalls = [];
            public array $batchCalls = [];

            public function __construct(private readonly array $scopes)
            {
            }

            public function player_scope(int $id): ?array
            {
                $this->singleCalls[] = $id;
                return $this->scopes[$id] ?? null;
            }

            /** @return array<int, ?array> */
            public function player_scopes(array $ids): array
            {
                $this->batchCalls[] = $ids;
                $out = [];
                foreach ($ids as $id) {
                    $out[$id] = $this->scopes[$id] ?? null;
                }
                return $out;
            }
        };
    }

    /** Players 11, 12, 11 again, 13 and an unknown 99, plus one item with no subject. */
    private static function collection(): Result
    {
        $rows = [];
        foreach ([11, 12, 11, 13, 99, 0] as $id) {
            $rows[] = ['player_id' => $id, 'persona' => 'P' . $id, 'given' => 'G' . $id, 'surname' => 'S' . $id];
        }
        return Result::collection($rows, 'T', null, static fn (array $r): Subject => $r['player_id'] > 0 ? Subject::player($r['player_id']) : Subject::none());
    }

    private static function present(object $facts): Response
    {
        PolicySupport::useFacts($facts);
        $vis = static fn (string $v): array => ['type' => 'string', 'nullable' => false, 'visibility' => $v];
        $presenter = new Presenter(['T' => [
            'type' => 'object', 'nullable' => false, 'required' => ['player_id', 'persona'],
            'properties' => [
                'player_id' => ['type' => 'integer', 'nullable' => false, 'visibility' => 'public'],
                'persona' => $vis('public'),
                'given' => $vis('player.given_name'),
                'surname' => $vis('player.surname'),
            ],
        ]]);
        $request = new Request('GET', '/v2/x', [], [], '', [], '127.0.0.1', 'rid');
        $request->principal = PrincipalFactory::anonymous();
        $result = self::collection();
        return (new Present($presenter))->handle($request, static function () use ($result): Response {
            $r = new Response(200);
            $r->internal['result'] = $result;
            return $r;
        });
    }

    public function testCollectionReadsPlayerFactsInOneBatch(): void
    {
        $facts = self::facts(true);
        self::present($facts);
        $this->assertSame([[11, 12, 13, 99]], $facts->batchCalls);
        $this->assertSame([], $facts->singleCalls);
    }

    public function testBatchedOutputEqualsThePerItemPath(): void
    {
        $batched = self::present(self::facts(true));
        $perItem = self::present(self::facts(false));
        $this->assertSame($perItem->body, $batched->body);
        $this->assertSame($perItem->internal, $batched->internal);
        $data = json_decode((string) $batched->body, true)['data'];
        $this->assertCount(6, $data);
        $this->assertSame(['player_id' => 11, 'persona' => 'P11'], $data[0]); // real names are never public (P2-03)
        $this->assertTrue($batched->internal['person']);
    }

    public function testFacadeWithoutBatchMethodFallsBackToOneReadPerDistinctPlayer(): void
    {
        $facts = self::facts(false);
        self::present($facts);
        $this->assertSame([11, 12, 13, 99], $facts->singleCalls);
    }
}

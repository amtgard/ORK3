<?php

declare(strict_types=1);

/**
 * F-30 G-05: the note routes are not an ownership oracle. For each caller that may not use a note, the status is the
 * same whether the (player, note) pair matches, does not match, or names a missing note, so sequential note ids cannot
 * be scanned for each player's note count.
 *
 *   - a key holding players:sensitive with no actor: 401 actor_required for every pair;
 *   - a signed-in non-officer (and an officer of another kingdom): 403 forbidden for every pair, decided on the path
 *     player before the note row is read, so neither the status nor the time taken depends on the note (fix round 1).
 */
use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\Policy\PolicySupport;

final class PlayerNotesOracleTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:sensitive']];

    private ApiFactsFixture $fx;
    private int $owner;       // the note's player
    private int $other;       // another player of the same park
    private int $stranger;    // signed in, no authority
    private int $farOfficer;  // edit authority over a park in another kingdom
    private int $officer;     // edit authority over the owner's park
    private int $note;        // a note on $owner

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $kingdom = $this->fx->insert('kingdom', ['name' => "NOK$tag", 'abbreviation' => 'NO', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $park = $this->fx->insert('park', ['kingdom_id' => $kingdom, 'name' => "NOKpark$tag", 'abbreviation' => 'NP', 'active' => 'Active']);
        $farKingdom = $this->fx->insert('kingdom', ['name' => "NOKfar$tag", 'abbreviation' => 'NF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $farPark = $this->fx->insert('park', ['kingdom_id' => $farKingdom, 'name' => "NOKfarpark$tag", 'abbreviation' => 'NF', 'active' => 'Active']);
        $home = ['kingdom_id' => $kingdom, 'park_id' => $park];
        $this->owner = $this->fx->player($home);
        $this->other = $this->fx->player($home);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0]);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $farKingdom, 'park_id' => $farPark]);
        $this->officer = $this->fx->player($home);
        $grant = fn (int $p, array $scope) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $grant($this->officer, ['park_id' => $park]);
        $grant($this->farOfficer, ['park_id' => $farPark]);
        $this->note = $this->fx->insert('mundane_note', [
            'mundane_id' => $this->owner, 'note' => 'Seeded', 'description' => 'seeded', 'given_by' => '', 'date' => '2026-09-01', 'date_complete' => '0000-00-00',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    /** @return array<string,array{0:string,1:?array}> the note-id routes: method and body */
    private static function routes(): array
    {
        return ['PATCH' => ['PATCH', ['title' => 'probe']], 'DELETE' => ['DELETE', null]];
    }

    /** @return array<string,array{0:int,1:int}> (player in the path, note id) */
    private function pairs(): array
    {
        return [
            'matching' => [$this->owner, $this->note],
            'non-matching' => [$this->other, $this->note],
            'missing note' => [$this->owner, 2147000000],
        ];
    }

    private function path(int $player, int $note): string
    {
        return "/v2/players/$player/notes/$note";
    }

    private function noteExists(): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_note_id = ?');
        $st->execute([$this->note]);
        return (int) $st->fetchColumn() === 1;
    }

    public function testKeyWithoutActorGetsTheSame401ForEveryPair(): void
    {
        foreach (self::routes() as $label => [$method, $body]) {
            foreach ($this->pairs() as $pair => [$player, $note]) {
                $r = $this->call($method, $this->path($player, $note), ['key' => self::KEY] + ($body !== null ? ['body' => $body] : []));
                $this->assertSame(401, $r->status, "$label $pair: " . $r->body);
                $this->assertProblem($r, 401, 'actor_required');
            }
        }
        $this->assertTrue($this->noteExists());
    }

    public function testSignedInNonOfficerGetsTheSame403ForEveryPair(): void
    {
        foreach ([$this->stranger, $this->other, $this->owner, $this->farOfficer] as $actor) {
            foreach (self::routes() as $label => [$method, $body]) {
                foreach ($this->pairs() as $pair => [$player, $note]) {
                    $r = $this->call($method, $this->path($player, $note), ['key' => self::KEY, 'actor' => $actor] + ($body !== null ? ['body' => $body] : []));
                    $this->assertSame(403, $r->status, "actor $actor, $label $pair: " . $r->body);
                    $this->assertProblem($r, 403, 'forbidden');
                }
            }
        }
        $this->assertTrue($this->noteExists());
    }

    /**
     * I-1: no timing channel. Driving the compiled policy of each note-id route through the engine with a facts spy,
     * a refused caller never causes the note row to be read, for any pair; the home officer does.
     */
    public function testARefusedCallerNeverReadsTheNoteRow(): void
    {
        $spy = new class () {
            public array $calls = [];
            private \ApiFacts $real;

            public function __construct()
            {
                $this->real = new \ApiFacts();
            }

            public function __call(string $m, array $a): mixed
            {
                $this->calls[] = $m;
                return $this->real->$m(...$a);
            }
        };
        $engine = (new PolicyEngine(new PolicyRegistry()))->onDenied(static function (): void {
        });
        $run = function (array $policy, int $actor, int $player, int $note) use ($engine, $spy): int {
            $spy->calls = [];
            PolicySupport::useFacts($spy);
            $r = new Request('PATCH', '/v2/x', [], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
            $r->params = ['player_id' => $player, 'note_id' => $note];
            try {
                $engine->enforce($policy, new Principal(['api_key_id' => 1], $actor, 'session', 't', []), $r);
                return 200;
            } catch (Problem $p) {
                return $p->status;
            } finally {
                PolicySupport::useFacts(null);
            }
        };
        try {
            foreach (['updatePlayerNote', 'deletePlayerNote'] as $op) {
                $policy = $this->compiledRoute($op)['policy'];
                foreach ([$this->stranger, $this->owner, $this->farOfficer] as $actor) {
                    foreach ($this->pairs() as $pair => [$player, $note]) {
                        $this->assertSame(403, $run($policy, $actor, $player, $note), "$op, actor $actor, $pair");
                        $this->assertNotContains('note_scope', $spy->calls, "$op, actor $actor, $pair");
                    }
                }
                $this->assertSame(200, $run($policy, $this->officer, $this->owner, $this->note));
                $this->assertContains('note_scope', $spy->calls, "$op: the allowed officer's note is verified");
            }
        } finally {
            PolicySupport::useFacts(null);
        }
    }

    public function testTheHomeOfficerStillReachesTheNoteAndOnlyUnderItsPlayer(): void
    {
        $r = $this->call('PATCH', $this->path($this->other, $this->note), ['key' => self::KEY, 'actor' => $this->officer, 'body' => ['title' => 'x']]);
        $this->assertProblem($r, 404, 'not_found');
        $r = $this->call('PATCH', $this->path($this->owner, $this->note), ['key' => self::KEY, 'actor' => $this->officer, 'body' => ['title' => 'Edited']]);
        $this->assertSame(200, $r->status, (string) $r->body);
    }
}

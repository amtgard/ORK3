<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W14MediaTestCase.php';

/**
 * W-14 fix round 2: media writes on another player follow W-01's guards (an ORK admin's record and a player holding authority the actor
 * does not cover are 403 with nothing changed), and a retired unit's media is 409. Counts are scoped to fixture ids.
 */
final class MediaWriteGuardsTest extends W14MediaTestCase
{
    /** @return array<string,int> label => player id: a kingdom-grant holder and a global admin, both homed in the actor's park */
    private function protectedTargets(): array
    {
        $admin = $this->w->person($this->w->kA, $this->w->parkA);
        $this->w->grant($admin, [], 'admin');
        return ['kingdom grant holder' => $this->w->kingdomEdit, 'global admin' => $admin];
    }

    /** Every write on a player's media, as [label, method, path tail, body-or-bytes kind]. */
    private function writes(int $id, int $other): array
    {
        $p = "/v2/players/$id";
        return [
            ['PUT heraldry', 'PUT', "$p/heraldry", 'file'], ['DELETE heraldry', 'DELETE', "$p/heraldry", null],
            ['PUT image', 'PUT', "$p/image", 'file'], ['DELETE image', 'DELETE', "$p/image", null],
            ['PUT banner', 'PUT', "$p/banner", 'file'], ['PATCH banner', 'PATCH', "$p/banner", ['vignette' => false]],
            ['DELETE banner', 'DELETE', "$p/banner", null], ['copy banner', 'POST', "$p/banner/copies", ['source_player_id' => $other]],
        ];
    }

    public function testAParkOfficerCannotWriteMediaOfAPlayerWhoseAuthorityTheyDoNotCover(): void
    {
        $actor = $this->w->parkEdit;
        $source = $this->w->player2;
        file_put_contents($this->w->path('banner', 'player', $source, 'png'), self::png());
        $this->w->setColumns('player', $source, ['has_banner' => 1]);
        foreach ($this->protectedTargets() as $label => $target) {
            $before = $this->w->mediaRow('player', $target);
            foreach ($this->writes($target, $source) as [$what, $method, $path, $payload]) {
                $r = $payload === 'file'
                    ? $this->upload($method, $path, self::png(), $actor)
                    : $this->call($method, $path, ['key' => $this->key(), 'actor' => $actor] + ($payload !== null ? ['body' => $payload] : []));
                $this->assertProblem($r, 403, 'forbidden');
                $this->assertSame($before, $this->w->mediaRow('player', $target), "$label: $what changed nothing");
            }
            foreach (['heraldry', 'banner', 'image'] as $kind) {
                $this->assertSame([], $this->w->files($kind, 'player', $target), "$label: no $kind file");
            }
        }
    }

    public function testSelfWritesAreUnchangedForTheSameTargets(): void
    {
        foreach ($this->protectedTargets() as $label => $target) {
            $this->assertSame(200, $this->upload('PUT', "/v2/players/$target/heraldry", self::png(), $target)->status, "$label heraldry");
            $this->assertSame(200, $this->upload('PUT', "/v2/players/$target/banner", self::png(), $target)->status, "$label banner");
            $this->assertSame(204, $this->call('DELETE', "/v2/players/$target/heraldry", ['key' => $this->key(), 'actor' => $target])->status, "$label delete");
        }
    }

    public function testAKingdomOfficerWhoCoversThePlayerStillWrites(): void
    {
        // a plain member is covered by a park officer: unchanged behaviour
        $this->assertSame(200, $this->upload('PUT', '/v2/players/' . $this->w->player . '/image', self::png(), $this->w->parkEdit)->status);
    }

    public function testARetiredUnitsMediaWritesAre409(): void
    {
        $id = $this->w->unit;
        $this->w->setColumns('unit', $id, ['active' => 'Retired', 'has_banner' => 1]);
        file_put_contents($this->w->path('banner', 'unit', $id, 'png'), self::png());
        $before = $this->w->mediaRow('unit', $id);
        $a = $this->w->unitOwner;
        $u = "/v2/units/$id";
        foreach ([
            $this->upload('PUT', "$u/heraldry", self::png(), $a), $this->call('DELETE', "$u/heraldry", ['key' => $this->key(), 'actor' => $a]),
            $this->upload('PUT', "$u/banner", self::png(), $a), $this->call('PATCH', "$u/banner", ['key' => $this->key(), 'actor' => $a, 'body' => ['vignette' => false]]),
            $this->call('DELETE', "$u/banner", ['key' => $this->key(), 'actor' => $a]),
            $this->call('POST', "$u/banner/copies", ['key' => $this->key(), 'actor' => $a, 'body' => ['source_unit_id' => $this->w->unit2]]),
        ] as $r) {
            $this->assertProblem($r, 409, 'conflict');
        }
        $this->assertSame($before, $this->w->mediaRow('unit', $id));
        $this->assertSame(['png'], $this->w->files('banner', 'unit', $id), 'the banner file is untouched');
        $this->assertSame([], $this->w->files('heraldry', 'unit', $id));
    }
}

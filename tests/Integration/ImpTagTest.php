<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP tag vocabulary: suggestions, photo tagging, and the ORK-admin rename /
 * merge / delete operations. Every tag here is created by a fixture player and
 * every photo is owned by the fixture kingdom, so impCleanup() removes them.
 */
final class ImpTagTest extends TestCase
{
    use ImpOrgFixture;

    private ImpTag $tags;

    private int $k = 0;

    private int $y = 0;

    /** ORK admin (global AUTH_ADMIN grant). */
    private int $admin = 0;

    /** Kingdom officer: a manager, but not an ORK admin. */
    private int $kOfficer = 0;

    private string $marker = '';

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->tags = new ImpTag();

        $this->k = $this->kingdom('impTagK');
        $this->y = $this->park($this->k, 'impTagY');
        $this->admin = $this->player('impTagA', $this->y, $this->k);
        $this->officer($this->admin, AUTH_ADMIN, 0, AUTH_ADMIN);
        $this->kOfficer = $this->player('impTagKO', $this->y, $this->k);
        $this->officer($this->kOfficer, AUTH_KINGDOM, $this->k, AUTH_CREATE);
        $this->marker = substr(md5(random_bytes(8)), 0, 10);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->exec(
                'DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call LIKE 'Imp::%'
                   AND by_whom_id IN (" . (int) $this->admin . ',' . (int) $this->kOfficer . ')'
            );
        }
        $this->impCleanup();
        $this->tearDownFixture();
    }

    private function photo(int $k = 0, string $status = 'active'): int
    {
        $st = $this->pdo->prepare(
            'INSERT INTO ' . DB_PREFIX . "imp_photo
             (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
              photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
             VALUES (?, 0, ?, 'tag test', '', 'amr-1.0', 0, 1, 'Tester', NOW(), 100, 100, ?, ?, NOW(), NOW())"
        );
        $st->execute([$k > 0 ? $k : $this->k, $this->admin, md5(random_bytes(16)), $status]);
        return (int) $this->pdo->lastInsertId();
    }

    private function tagId(string $name): int
    {
        $st = $this->pdo->prepare('SELECT imp_tag_id FROM ' . DB_PREFIX . 'imp_tag WHERE name = ?');
        $st->execute([$name]);
        return (int) $st->fetchColumn();
    }

    /** @return list<int> tag ids on a photo */
    private function photoTagIds(int $photoId): array
    {
        $st = $this->pdo->prepare('SELECT imp_tag_id FROM ' . DB_PREFIX . 'imp_photo_tag WHERE imp_photo_id = ? ORDER BY imp_tag_id');
        $st->execute([$photoId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_suggest_prefix_before_substring(): void
    {
        $this->tags->setActor($this->admin);
        // 'warrior' is a seed tag; ensure() is a no-op for it when the seed is present.
        $this->tags->ensure(['warrior']);
        $swarm = 'swarm-' . $this->marker;
        [$swarmId] = $this->tags->ensure([$swarm]);
        // One use each (suggest offers only tags in use, or seeded): by uses alone, or by
        // name, 'swarm-…' would sort first; prefix matches must still lead.
        $photo = $this->photo();
        $this->tags->setPhotoTags($photo, [$swarm]);
        $this->tags->setPhotoTags($this->photo(), ['warrior']);

        $names = array_column($this->tags->suggest('war', 200), 'name');
        $this->assertContains('warrior', $names);
        $this->assertContains($swarm, $names);
        $this->assertLessThan(array_search($swarm, $names, true), array_search('warrior', $names, true));
        foreach ($this->tags->suggest('war', 200) as $row) {
            $this->assertSame(['id', 'name', 'uses'], array_keys($row));
            if ($row['id'] === $swarmId) {
                $this->assertSame(1, $row['uses']);
            }
        }
    }

    /**
     * DR34/DR17: a member's typeahead offers only tags on active photos they
     * can see (plus the seeded vocabulary), and 'uses' counts only those.
     */
    public function test_suggest_is_scoped_to_visible_active_photos(): void
    {
        $d = $this->kingdom('impTagD');
        $dOfficer = $this->player('impTagDO', 0, $d);
        $this->officer($dOfficer, AUTH_KINGDOM, $d, AUTH_CREATE);
        $nobody = $this->player('impTagN', $this->y, $this->k);
        $this->impEnable($this->k);
        $this->impEnable($d);

        $this->tags->setActor($this->kOfficer);
        $kTag = 'kt-' . $this->marker;
        $dTag = 'dt-' . $this->marker;
        $hidTag = 'ht-' . $this->marker;
        $this->tags->setPhotoTags($this->photo(), [$kTag]);
        $this->tags->setPhotoTags($this->photo(), [$kTag]);
        $this->tags->setPhotoTags($this->photo(0, 'hidden'), [$kTag, $hidTag]);
        $this->tags->setPhotoTags($this->photo(0, 'removed'), [$kTag]);
        $this->tags->setPhotoTags($this->photo($d), [$dTag]);

        $uses = fn (int $actor): array => array_column(($this->tags->setActor($actor) ?? $this->tags)->suggest($this->marker, 50), 'uses', 'name');
        $this->assertSame([$kTag => 2], $uses($this->kOfficer), "K sees its own tag, counted on its two active photos; not D's, not one only on a hidden photo");
        $this->assertSame([$dTag => 1], $uses($dOfficer));
        $this->assertSame([], $uses($nobody), 'no scope, no suggestions');
        $this->assertSame([$kTag => 2, $dTag => 1], $uses($this->admin), 'ORK admins: every tag on an active photo');

        // A kingdom officer reaches its parks' photos too (roles climb down).
        $parkTag = 'pt-' . $this->marker;
        $st = $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "imp_photo
             (owner_kingdom_id, owner_park_id, uploader_id, title, description, release_version, credit_required,
              photographer_is_uploader, photographer_credit, attested_at, width, height, file_key, status, created_at, updated_at)
             VALUES (?, ?, ?, 'park tag', '', 'amr-1.0', 0, 1, 'Tester', NOW(), 100, 100, ?, 'active', NOW(), NOW())");
        $st->execute([$this->k, $this->y, $this->admin, md5(random_bytes(16))]);
        $this->tags->setPhotoTags((int) $this->pdo->lastInsertId(), [$parkTag]);
        $this->assertSame([$kTag => 2, $parkTag => 1], $uses($this->kOfficer), "the K officer sees park Y's tag");
        $this->assertSame([$dTag => 1], $uses($dOfficer), "but D's officer doesn't");

        // The seeded starter vocabulary stays on offer.
        if ((string) $this->scalar('SELECT created_by FROM ' . DB_PREFIX . "imp_tag WHERE name = 'warrior'") === '0') {
            $this->tags->setActor($dOfficer);
            $this->assertContains('warrior', array_column($this->tags->suggest('warrior'), 'name'));
        }

        // The admin list counts active photos only.
        $this->tags->setActor($this->admin);
        $list = array_column($this->tags->adminList()['Tags'], 'uses', 'name');
        $this->assertSame([2, 0, 1], [$list[$kTag], $list[$hidTag], $list[$parkTag]]);
    }

    public function test_ensure_normalizes_dedupes_and_reuses(): void
    {
        $this->tags->setActor($this->admin);
        $a = 'alpha ' . $this->marker;
        $ids = $this->tags->ensure([$a, strtoupper($a), '  ', '--', 'warrior']);
        $this->assertCount(2, $ids);
        $this->assertSame($this->tagId('alpha-' . $this->marker), $ids[0]);
        $this->assertSame($this->tagId('warrior'), $ids[1]);
        $this->assertSame($ids, $this->tags->ensure(['alpha-' . $this->marker, 'Warrior']));
    }

    public function test_set_photo_tags_replaces_and_tags_for_lists(): void
    {
        $this->tags->setActor($this->admin);
        $p1 = $this->photo();
        $p2 = $this->photo();
        $b = 'beta-' . $this->marker;
        $this->tags->setPhotoTags($p1, ['warrior', $b]);
        $this->tags->setPhotoTags($p1, ['Melee', $b]);

        $map = $this->tags->tagsFor([$p1, $p2]);
        $this->assertSame([$b, 'melee'], $map[$p1]);
        $this->assertSame([], $map[$p2]);
    }

    public function test_merge_when_photo_has_both(): void
    {
        $this->tags->setActor($this->admin);
        [$a, $b] = $this->tags->ensure(['ma-' . $this->marker, 'mb-' . $this->marker]);
        $photo = $this->photo();
        $this->tags->setPhotoTags($photo, ['ma-' . $this->marker, 'mb-' . $this->marker]);

        $r = $this->tags->merge([$a], $b);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame([$b], $this->photoTagIds($photo));
        $this->assertSame(0, $this->tagId('ma-' . $this->marker));
    }

    public function test_merge_moves_photo_with_only_source(): void
    {
        $this->tags->setActor($this->admin);
        [$a, $b] = $this->tags->ensure(['mc-' . $this->marker, 'md-' . $this->marker]);
        $photo = $this->photo();
        $this->tags->setPhotoTags($photo, ['mc-' . $this->marker]);

        $this->assertSame(0, $this->tags->merge([$a], $b)['Status']);
        $this->assertSame([$b], $this->photoTagIds($photo));
    }

    public function test_rename_onto_existing_merges(): void
    {
        $this->tags->setActor($this->admin);
        [$a, $b] = $this->tags->ensure(['ra-' . $this->marker, 'rb-' . $this->marker]);
        $photo = $this->photo();
        $this->tags->setPhotoTags($photo, ['ra-' . $this->marker]);

        $r = $this->tags->rename($a, 'RB ' . $this->marker);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame(0, $this->tagId('ra-' . $this->marker));
        $this->assertSame([$b], $this->photoTagIds($photo));
    }

    public function test_rename_to_new_name_and_invalid(): void
    {
        $this->tags->setActor($this->admin);
        [$a] = $this->tags->ensure(['rc-' . $this->marker]);
        $r = $this->tags->rename($a, 'Renamed ' . $this->marker);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame($a, $this->tagId('renamed-' . $this->marker));
        $this->assertSame(1, $this->tags->rename($a, '!!')['Status']);
    }

    public function test_delete_removes_tag_and_photo_rows(): void
    {
        $this->tags->setActor($this->admin);
        [$a] = $this->tags->ensure(['da-' . $this->marker]);
        $photo = $this->photo();
        $this->tags->setPhotoTags($photo, ['da-' . $this->marker, 'warrior']);

        $r = $this->tags->delete([$a]);
        $this->assertSame(0, $r['Status'], $r['Error']);
        $this->assertSame(0, $this->tagId('da-' . $this->marker));
        $this->assertSame([$this->tagId('warrior')], $this->photoTagIds($photo));
    }

    public function test_admin_list_shape(): void
    {
        $this->tags->setActor($this->admin);
        $this->tags->ensure(['warrior']);
        $r = $this->tags->adminList();
        $this->assertSame(0, $r['Status']);
        $row = array_values(array_filter($r['Tags'], static fn (array $t): bool => $t['name'] === 'warrior'))[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame(['id', 'name', 'uses', 'created_at'], array_keys($row));
    }

    public function test_admin_ops_denied_for_non_admin(): void
    {
        $this->tags->setActor($this->admin);
        [$a, $b] = $this->tags->ensure(['xa-' . $this->marker, 'xb-' . $this->marker]);

        foreach ([$this->kOfficer, 0] as $actor) {
            $this->tags->setActor($actor);
            $this->assertSame(3, $this->tags->adminList()['Status']);
            $this->assertSame(3, $this->tags->rename($a, 'xc-' . $this->marker)['Status']);
            $this->assertSame(3, $this->tags->merge([$a], $b)['Status']);
            $this->assertSame(3, $this->tags->delete([$a])['Status']);
        }
        $this->assertSame($a, $this->tagId('xa-' . $this->marker));
        $this->assertSame($b, $this->tagId('xb-' . $this->marker));
    }
}

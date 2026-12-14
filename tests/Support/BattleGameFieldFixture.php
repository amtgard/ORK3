<?php

declare(strict_types=1);

/**
 * Field base fixture (phase 5). Uses BattleGameFixture for the org rows (kingdom(), park(), player(),
 * officer(), shareOrg() ...), so a test class uses only this trait. Every field it makes is named
 * BGLTEST ..., so teardown (and the stray sweep) finds it; fields a test made through the domain class
 * for a fixture player are found by owner or creator.
 */
trait BattleGameFieldFixture
{
    use BattleGameFixture;

    /** @var list<int> */
    private array $fxFields = [];

    private int $fieldSeq = 0;

    private function setUpBattleGameFieldFixture(): void
    {
        $this->setUpBattleGameFixture();
        $this->fxFields = [];
        $this->fieldSweepStrays();
    }

    private function fieldSweepStrays(): void
    {
        $ids = $this->pdo->query("SELECT field_id FROM " . DB_PREFIX . "battlegame_field WHERE name LIKE 'BGLTEST%'")->fetchAll(PDO::FETCH_COLUMN);
        $this->fieldDelete(array_map('intval', $ids));
    }

    private function fieldDelete(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $p  = DB_PREFIX;
        $in = implode(',', array_map('intval', $ids));
        $this->pdo->exec("DELETE FROM {$p}battlegame_field_rule WHERE field_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_field_version WHERE field_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_activity WHERE subject_type = 'field' AND subject_id IN ($in)");
        $this->pdo->exec("DELETE FROM {$p}battlegame_field WHERE field_id IN ($in)");
    }

    private function tearDownBattleGameFieldFixture(): void
    {
        $this->fieldDelete($this->fxFields);
        if ($this->fx['mundane']) {
            $in  = implode(',', array_map('intval', $this->fx['mundane']));
            $own = $this->pdo->query("SELECT field_id FROM " . DB_PREFIX . "battlegame_field WHERE created_by IN ($in) OR (owner_type = 'player' AND owner_id IN ($in))")->fetchAll(PDO::FETCH_COLUMN);
            $this->fieldDelete(array_map('intval', $own));
        }
        if ($this->fx['park'] || $this->fx['kingdom']) {
            $conds = [];
            if ($this->fx['park']) {
                $conds[] = "(owner_type = 'park' AND owner_id IN (" . implode(',', array_map('intval', $this->fx['park'])) . '))';
            }
            if ($this->fx['kingdom']) {
                $conds[] = "(owner_type = 'kingdom' AND owner_id IN (" . implode(',', array_map('intval', $this->fx['kingdom'])) . '))';
            }
            $org = $this->pdo->query('SELECT field_id FROM ' . DB_PREFIX . 'battlegame_field WHERE ' . implode(' OR ', $conds))->fetchAll(PDO::FETCH_COLUMN);
            $this->fieldDelete(array_map('intval', $org));
        }
        $this->fxFields = [];
        $this->tearDownBattleGameFixture();
    }

    /** The document of a shared fixture file (tests/fixtures/battlegame-maps/<name>.json). */
    private function mapDoc(string $name = 'field-valid-rect'): array
    {
        $fx = json_decode((string) file_get_contents(ORK3_ROOT . '/tests/fixtures/battlegame-maps/' . $name . '.json'), true);
        return $fx['doc'];
    }

    private function mapRaw(string $name = 'field-valid-rect'): string
    {
        return json_encode($this->mapDoc($name));
    }

    /**
     * Insert a field and its version 1 directly. $set overrides any ork_battlegame_field column
     * (owner_type, owner_id, visibility, scope_*, status ...); the default owner is the player $ownerUid.
     */
    private function fieldRowInsert(int $ownerUid, array $set = [], string $docName = 'field-valid-rect'): int
    {
        $now = date('Y-m-d H:i:s');
        $cols = ['owner_type' => 'player', 'owner_id' => $ownerUid, 'created_by' => $ownerUid, 'name' => 'BGLTEST field ' . (++$this->fieldSeq),
                 'grid_w' => 20, 'grid_h' => 14, 'playable_cells' => 160, 'nogo_cells' => 0, 'current_version' => 1,
                 'visibility' => 'private', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now];
        $id = $this->bglInsert('battlegame_field', array_merge($cols, $set));
        $this->fxFields[] = $id;
        $this->bglInsert('battlegame_field_version', ['field_id' => $id, 'version' => 1, 'doc' => json_encode($this->mapDoc($docName)), 'doc_schema' => 1,
            'change_note' => '', 'created_by' => $ownerUid, 'created_at' => $now]);
        return $id;
    }

    private function trackField(int $id): void
    {
        $this->fxFields[] = $id;
    }

    private function fieldRow(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        // Strings throughout (the driver may hand back ints), so assertions read the same everywhere.
        return array_map(static fn($v) => $v === null ? null : (string) $v, $row);
    }

    private function fieldMeta(string $name = 'BGLTEST drawn'): array
    {
        return ['name' => $name, 'address' => '', 'notes' => '', 'surface' => 'grass', 'environment' => 'outdoor', 'park_id' => 0];
    }
}

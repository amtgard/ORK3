<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * IMP suite schema: the 30 suite tables from the five 2026-12-08 migrations
 * exist, the spec's two changes to the design DDL are in place, the existing
 * ork_imp_photo table is untouched, and every module fixture cleanup runs.
 */
final class ImpSuiteSchemaTest extends TestCase
{
    use ImpBrandFixture;
    use ImpPrintFixture;
    use ImpPressFixture;
    use ImpPlanFixture;

    private const TABLES = ['user_mark', 'scope_mark', 'brand', 'brand_mark', 'brand_mark_file', 'brand_log', 'design', 'design_photo',
        'press_kit', 'press_item', 'press_version', 'press_version_photo', 'press_hide', 'press_download', 'photo_press',
        'plan_setting', 'plan_channel', 'plan_campaign', 'plan_campaign_event', 'plan_item', 'plan_item_channel', 'plan_asset',
        'plan_asset_photo', 'plan_item_kit', 'plan_log', 'plan_notice', 'plan_series', 'plan_series_occurrence', 'plan_dismissal', 'plan_feed'];

    /** ork_imp_photo's columns as the foundation migration defines them. */
    private const PHOTO_COLUMNS = ['imp_photo_id', 'owner_kingdom_id', 'owner_park_id', 'uploader_id', 'title', 'description',
        'release_version', 'credit_required', 'photographer_is_uploader', 'photographer_credit', 'photographer_url', 'attested_at', 'focal_x', 'focal_y',
        'width', 'height', 'file_key', 'status', 'created_at', 'updated_at'];

    protected function setUp(): void
    {
        $this->setUpFixture();
    }

    protected function tearDown(): void
    {
        $this->impBrandCleanup();
        $this->printCleanup();
        $this->pressCleanup();
        $this->planCleanup();
        if (isset($this->pdo)) {
            $this->tearDownFixture();
        }
    }

    public function testAllThirtyTablesExist(): void
    {
        $this->assertCount(30, self::TABLES);
        foreach (self::TABLES as $t) {
            $this->assertSame(1, $this->tableCount(DB_PREFIX . 'imp_' . $t), $t);
        }
    }

    public function testSpecChangesAreInTheSchema(): void
    {
        $this->assertSame('varchar(200)', $this->columnType('imp_brand', 'about_one'));
        $this->assertStringNotContainsString("'about'", $this->columnType('imp_press_item', 'type'));
        $this->assertSame([], $this->alteredColumns('imp_photo'));   // its foundation columns and photographer_url (2026-12-26g), nothing else
        $this->assertSame('YES', $this->columnNullable('imp_press_item', 'show_until'));
        $this->assertSame('YES', $this->columnNullable('imp_press_item', 'review_by'));
    }

    public function testEveryFixtureCleanupRunsClean(): void
    {
        $this->impBrandCleanup();
        $this->printCleanup();
        $this->pressCleanup();
        $this->planCleanup();
        $this->addToAssertionCount(1);   // no SQL error
    }

    public function testCleanupsRemoveTheFixturesScopeRows(): void
    {
        $k = $this->kingdom('impSchemaK');
        $x = $this->park($k, 'impSchemaX');
        $u = $this->player('impSchemaU', $x, $k);
        $p = DB_PREFIX;
        $this->pdo->exec("INSERT INTO {$p}imp_scope_mark (kingdom_id, park_id, mundane_id, mark, marked_at) VALUES ({$k}, {$x}, {$u}, 'team_reviewed', NOW())");
        $this->pdo->exec("INSERT INTO {$p}imp_user_mark (mundane_id, mark, marked_at) VALUES ({$u}, 'reports_seen', NOW())");
        $this->pdo->exec("INSERT INTO {$p}imp_brand (kingdom_id, park_id, palette_json, taglines_json, hashtags_json, handles_json, required_json, voice_words_json, rules_json, created_at, updated_at)
                          VALUES ({$k}, 0, '[]', '[]', '[]', '[]', '[]', '[]', '[]', NOW(), NOW())");
        $this->pdo->exec("INSERT INTO {$p}imp_design (kingdom_id, park_id, name, doc, created_by, created_at, updated_by, updated_at)
                          VALUES ({$k}, {$x}, 'Schema test', '{}', {$u}, NOW(), {$u}, NOW())");
        $this->pdo->exec("INSERT INTO {$p}imp_press_kit (kingdom_id, park_id, created_at, updated_at) VALUES ({$k}, {$x}, NOW(), NOW())");
        $this->pdo->exec("INSERT INTO {$p}imp_plan_setting (kingdom_id, park_id, updated_at) VALUES ({$k}, {$x}, NOW())");

        $this->impBrandCleanup();
        $this->printCleanup();
        $this->pressCleanup();
        $this->planCleanup();

        foreach (['imp_scope_mark' => "park_id = {$x}", 'imp_user_mark' => "mundane_id = {$u}", 'imp_brand' => "kingdom_id = {$k}",
            'imp_design' => "park_id = {$x}", 'imp_press_kit' => "park_id = {$x}", 'imp_plan_setting' => "park_id = {$x}"] as $t => $where) {
            $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM {$p}{$t} WHERE {$where}")->fetchColumn(), $t);
        }
    }

    private function tableCount(string $table): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$table]);

        return (int) $st->fetchColumn();
    }

    private function column(string $table, string $column, string $field): string
    {
        $st = $this->pdo->prepare(
            "SELECT {$field} FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
        );
        $st->execute([DB_PREFIX . $table, $column]);

        return (string) $st->fetchColumn();
    }

    private function columnType(string $table, string $column): string
    {
        return $this->column($table, $column, 'COLUMN_TYPE');
    }

    private function columnNullable(string $table, string $column): string
    {
        return $this->column($table, $column, 'IS_NULLABLE');
    }

    /** Columns of a table that are not in its foundation definition. */
    private function alteredColumns(string $table): array
    {
        $st = $this->pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([DB_PREFIX . $table]);
        $cols = $st->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotEmpty($cols, $table);

        return array_values(array_diff($cols, self::PHOTO_COLUMNS));
    }
}

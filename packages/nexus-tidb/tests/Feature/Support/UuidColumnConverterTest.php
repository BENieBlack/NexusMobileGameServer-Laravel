<?php

namespace NexusTidb\Tests\Feature\Support;

use Illuminate\Support\Facades\DB;
use NexusTidb\Support\UuidColumnConverter;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * UuidColumnConverter（主キーと参照列の型の変換）のテスト
 *
 * INFORMATION_SCHEMA を読んで ALTER TABLE を流す処理なので、shard の DB 上の一時テーブルで確かめる。
 * テーブルは tidb_probe_ で始まる名前で、テストの前後に作って消す。
 */
class UuidColumnConverterTest extends TestCase
{
    private const CONNECTION = 'shard1';

    private const PROBE_TABLES = ['tidb_probe_b', 'tidb_probe_a', 'tidb_probe_c', 'tidb_probe_d'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropProbeTables();

        // id が自動採番の親
        DB::connection(self::CONNECTION)->statement(
            "CREATE TABLE tidb_probe_a (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'probe id',
                name VARCHAR(20) NOT NULL,
                PRIMARY KEY (id)
            )"
        );

        // 親を参照する列（tidb_probe_a_id は、参照先のテーブル名に _id を付けたもの）
        DB::connection(self::CONNECTION)->statement(
            'CREATE TABLE tidb_probe_b (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                tidb_probe_a_id BIGINT UNSIGNED NULL,
                PRIMARY KEY (id)
            )'
        );

        // id を持たない表（列の変換を飛ばす確認用）
        DB::connection(self::CONNECTION)->statement(
            'CREATE TABLE tidb_probe_c (
                code VARCHAR(10) NOT NULL,
                PRIMARY KEY (code)
            )'
        );

        // 複合主キー（id と sub）の表。id は自動採番だが、主キーが id 単独ではないので候補にしない
        DB::connection(self::CONNECTION)->statement(
            'CREATE TABLE tidb_probe_d (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                sub INT NOT NULL,
                PRIMARY KEY (id, sub)
            )'
        );
    }

    protected function tearDown(): void
    {
        $this->dropProbeTables();

        parent::tearDown();
    }

    #[Test]
    public function to_uuid_turns_the_id_into_a_not_null_varchar36_and_keeps_the_comment(): void
    {
        UuidColumnConverter::toUuid(self::CONNECTION, 'tidb_probe_a');

        $column = $this->columnInfo('tidb_probe_a', 'id');
        $this->assertSame('varchar', $column->DATA_TYPE);
        $this->assertSame(36, (int) $column->CHARACTER_MAXIMUM_LENGTH);
        $this->assertSame('NO', $column->IS_NULLABLE);
        $this->assertSame('probe id', $column->COLUMN_COMMENT);
    }

    #[Test]
    public function to_auto_increment_turns_the_id_back_into_a_bigint_auto_increment(): void
    {
        UuidColumnConverter::toUuid(self::CONNECTION, 'tidb_probe_a');
        UuidColumnConverter::toAutoIncrement(self::CONNECTION, 'tidb_probe_a');

        $column = $this->columnInfo('tidb_probe_a', 'id');
        $this->assertSame('bigint', $column->DATA_TYPE);
        $this->assertStringContainsString('unsigned', (string) $column->COLUMN_TYPE);
        $this->assertSame('auto_increment', $column->EXTRA);
    }

    #[Test]
    public function reference_to_uuid_keeps_the_nullable_flag(): void
    {
        UuidColumnConverter::referenceToUuid(self::CONNECTION, 'tidb_probe_b', 'tidb_probe_a_id', true);

        $column = $this->columnInfo('tidb_probe_b', 'tidb_probe_a_id');
        $this->assertSame('varchar', $column->DATA_TYPE);
        $this->assertSame('YES', $column->IS_NULLABLE);
    }

    #[Test]
    public function reference_to_uuid_makes_a_not_null_reference_not_null(): void
    {
        DB::connection(self::CONNECTION)->statement('ALTER TABLE tidb_probe_b ADD COLUMN tidb_probe_a_required_id BIGINT UNSIGNED NOT NULL');

        UuidColumnConverter::referenceToUuid(self::CONNECTION, 'tidb_probe_b', 'tidb_probe_a_required_id', false);

        $column = $this->columnInfo('tidb_probe_b', 'tidb_probe_a_required_id');
        $this->assertSame('varchar', $column->DATA_TYPE);
        $this->assertSame('NO', $column->IS_NULLABLE);
    }

    #[Test]
    public function reference_to_bigint_turns_a_reference_back(): void
    {
        UuidColumnConverter::referenceToUuid(self::CONNECTION, 'tidb_probe_b', 'tidb_probe_a_id', true);
        UuidColumnConverter::referenceToBigInt(self::CONNECTION, 'tidb_probe_b', 'tidb_probe_a_id', true);

        $column = $this->columnInfo('tidb_probe_b', 'tidb_probe_a_id');
        $this->assertSame('bigint', $column->DATA_TYPE);
        $this->assertSame('YES', $column->IS_NULLABLE);
    }

    #[Test]
    public function a_comment_with_an_apostrophe_is_kept_as_it_is(): void
    {
        DB::connection(self::CONNECTION)->statement("ALTER TABLE tidb_probe_a MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'it''s a probe'");

        UuidColumnConverter::toUuid(self::CONNECTION, 'tidb_probe_a');

        $this->assertSame("it's a probe", $this->columnInfo('tidb_probe_a', 'id')->COLUMN_COMMENT);
    }

    #[Test]
    public function a_missing_column_is_skipped_without_an_error(): void
    {
        UuidColumnConverter::toUuid(self::CONNECTION, 'tidb_probe_c', 'id');

        $this->assertNull($this->columnInfoOrNull('tidb_probe_c', 'id'));
        $this->assertSame('varchar', $this->columnInfo('tidb_probe_c', 'code')->DATA_TYPE);
    }

    #[Test]
    public function finds_only_the_tables_whose_id_is_auto_increment(): void
    {
        $tables = UuidColumnConverter::findAutoIncrementIdTables(self::CONNECTION);

        $this->assertContains('tidb_probe_a', $tables);
        $this->assertContains('tidb_probe_b', $tables);
        $this->assertNotContains('tidb_probe_c', $tables);
        $this->assertNotContains('tidb_probe_d', $tables);
        // Laravel 自身の表は含めない
        $this->assertNotContains('migrations', $tables);
    }

    #[Test]
    public function finds_only_the_tables_whose_primary_key_is_a_single_id(): void
    {
        $tables = UuidColumnConverter::findSingleIdPrimaryKeyTables(self::CONNECTION);

        $this->assertContains('tidb_probe_a', $tables);
        $this->assertContains('tidb_probe_b', $tables);
        // 複合主キーは単独の id ではない
        $this->assertNotContains('tidb_probe_d', $tables);
        $this->assertNotContains('tidb_probe_c', $tables);
    }

    #[Test]
    public function finds_the_reference_columns_that_point_at_the_given_tables(): void
    {
        $references = UuidColumnConverter::findReferenceColumns(self::CONNECTION, ['tidb_probe_a']);

        $this->assertContains(
            ['table' => 'tidb_probe_b', 'column' => 'tidb_probe_a_id', 'isNullable' => true],
            $references,
        );

        // 参照先に入っていない表の列は含めない
        $this->assertSame([], UuidColumnConverter::findReferenceColumns(self::CONNECTION, ['tidb_probe_c']));
    }

    private function columnInfo(string $table, string $column): object
    {
        $info = $this->columnInfoOrNull($table, $column);
        $this->assertNotNull($info, "{$table}.{$column} が無い");

        return $info;
    }

    private function columnInfoOrNull(string $table, string $column): ?object
    {
        return DB::connection(self::CONNECTION)->selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_COMMENT, EXTRA
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column]
        );
    }

    private function dropProbeTables(): void
    {
        foreach (self::PROBE_TABLES as $table) {
            DB::connection(self::CONNECTION)->statement("DROP TABLE IF EXISTS {$table}");
        }
    }
}

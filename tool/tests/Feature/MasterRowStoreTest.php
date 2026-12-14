<?php

namespace Tests\Feature;

use App\Services\MasterRowStore;
use App\Services\MasterSchemaInspector;
use App\Services\MasterVersionDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * MasterRowStore（行の投入・コピー・NDJSON の書き出し・往復検査。db.md 6.5.1・6.6）のテスト。実物の MySQL（db-core のテスト用 DB）に、
 * テストごとの使い捨ての基底 DB と作業用 DB を作る（MasterVersionedTestCase）
 */
class MasterRowStoreTest extends MasterVersionedTestCase
{
    private MasterVersionDatabase $databases;

    private MasterRowStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databases = new MasterVersionDatabase;
        $this->store = new MasterRowStore(new MasterSchemaInspector);
    }

    private function newDatabase(): string
    {
        $name = $this->databases->naming->workName();
        $this->databases->createFromBase($name);

        return $name;
    }

    /**
     * @return array<string, array{adopted: array<int, array<string, mixed>>}>
     */
    private function folded(): array
    {
        return [
            'mst_item' => ['adopted' => [
                ['id' => 'b', 'columns' => ['name' => 'B', 'price' => ''], 'deploy_key' => '2026010101'],
                ['id' => 'a', 'columns' => ['name' => 'A', 'price' => '100', 'rarity' => 'C'], 'deploy_key' => '2026010101'],
            ]],
            'mst_item__l10n' => ['adopted' => [
                ['id' => 'a', 'language' => 'ja', 'columns' => ['name' => 'エー'], 'deploy_key' => '2026010101'],
            ]],
            'mst_empty' => ['adopted' => []],
        ];
    }

    /**
     * @return array{name: string, columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>}
     */
    private function definitionOf(string $database, string $table): array
    {
        foreach ($this->databases->inspector->schemaDefinition($this->databases->connection(), $database) as $definition) {
            if ($definition['name'] === $table) {
                return $definition;
            }
        }
        $this->fail("{$table} の定義がありません");
    }

    #[Test]
    public function load_foldedは採用行を入れ_行のある表の件数を返し_自動列は固定値になる(): void
    {
        $database = $this->newDatabase();

        $loaded = $this->store->loadFolded(DB::connection('master'), $database, $this->folded());

        $this->assertSame(['mst_item' => 2, 'mst_item__l10n' => 1], $loaded);
        $rows = DB::connection('master')->select("SELECT id, name, price, rarity, created_at, updated_at FROM `{$database}`.`mst_item` ORDER BY id");
        $this->assertSame(['a', 'b'], array_column($rows, 'id'));
        $this->assertSame('100', (string) $rows[0]->price);
        $this->assertNull($rows[1]->price);
        $this->assertSame(MasterRowStore::FIXED_TIMESTAMP, (string) $rows[0]->created_at);
        $this->assertSame(MasterRowStore::FIXED_TIMESTAMP, (string) $rows[1]->updated_at);
    }

    #[Test]
    public function load_foldedは基底_d_bに無い表で失敗したら表名つきで投げ_全部ロールバックする(): void
    {
        $database = $this->newDatabase();
        $folded = $this->folded() + ['mst_unknown' => ['adopted' => [['id' => 'x', 'columns' => [], 'deploy_key' => '1']]]];

        try {
            $this->store->loadFolded(DB::connection('master'), $database, $folded);
            $this->fail('RuntimeException になるはず');
        } catch (RuntimeException $e) {
            $this->assertSame('mst_unknown: 基底 DB に表がありません', $e->getMessage());
        }
        $this->assertSame(0, (int) DB::connection('master')->selectOne("SELECT COUNT(*) AS c FROM `{$database}`.`mst_item`")->c);
        $this->assertFalse(DB::connection('master')->transactionLevel() > 0);
    }

    #[Test]
    public function copy_rowsは全表の行を写し_失敗したら表名つきで投げる(): void
    {
        $from = $this->newDatabase();
        $to = $this->newDatabase();
        $this->store->loadFolded(DB::connection('master'), $from, $this->folded());

        $this->store->copyRows(DB::connection('master'), $from, $to);

        $this->assertSame(2, (int) DB::connection('master')->selectOne("SELECT COUNT(*) AS c FROM `{$to}`.`mst_item`")->c);
        $this->assertSame(1, (int) DB::connection('master')->selectOne("SELECT COUNT(*) AS c FROM `{$to}`.`mst_item__l10n`")->c);

        // 同じ主キーが既にあるので、2 回目は重複で失敗し、直前までの表名がメッセージに付く
        try {
            $this->store->copyRows(DB::connection('master'), $from, $to);
            $this->fail('RuntimeException になるはず');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('mst_item: ', $e->getMessage());
        }
    }

    #[Test]
    public function copy_rowsはコピー先が無いと投入に失敗した表名を付けて例外にする(): void
    {
        $from = $this->newDatabase();
        $this->store->loadFolded(DB::connection('master'), $from, $this->folded());

        try {
            $this->store->copyRows(DB::connection('master'), $from, $this->appName.'-testing-master-work-nothing');
            $this->fail('RuntimeException になるはず');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('mst_empty: ', $e->getMessage());
        }
    }

    #[Test]
    public function export_rowsは主キー昇順の_n_d_j_s_o_nを書き_行数と_s_h_a256_と_on_rowの行を返す(): void
    {
        $database = $this->newDatabase();
        $this->store->loadFolded(DB::connection('master'), $database, $this->folded());
        $definition = $this->definitionOf($database, 'mst_item');
        $path = tempnam(sys_get_temp_dir(), 'rowstore');
        $seen = [];

        try {
            $result = $this->store->exportRows($database, $definition, $path, function (array $row) use (&$seen): void {
                $seen[] = $row;
            });
            $expected = '{"id":"a","name":"A","price":"100","rarity":"C","deploy_key":"2026010101"}'."\n"
                .'{"id":"b","name":"B","price":null,"rarity":null,"deploy_key":"2026010101"}'."\n";

            $this->assertSame($expected, file_get_contents($path));
            $this->assertSame(['row_count' => 2, 'sha256' => hash('sha256', $expected)], $result);
            $this->assertSame(['a', 'b'], array_column($seen, 'id'));
            $this->assertSame('100', $seen[0]['price']);
            $this->assertNull($seen[1]['price']);
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function 複合主キーの列順が表の列順と違っても_export_rowsは主キーの列順で並べ_copy_rowsで写した先でも同じになる(): void
    {
        $from = $this->newDatabase();
        $to = $this->newDatabase();
        $connection = DB::connection('master');
        // 表の列順は (b, a)、主キーは (a, b)。主キーの列順なら x:1, x:2, y:1, y:2、表の列順で並べると x:1, y:1, x:2, y:2
        foreach ([$from, $to] as $database) {
            $connection->statement("CREATE TABLE `{$database}`.`mst_reversed` (b INT NOT NULL, a VARCHAR(255) NOT NULL, PRIMARY KEY (a, b))");
        }
        foreach ([[1, 'y'], [2, 'x'], [1, 'x'], [2, 'y']] as [$b, $a]) {
            $connection->table("{$from}.mst_reversed")->insert(['a' => $a, 'b' => $b]);
        }
        $this->store->copyRows($connection, $from, $to);

        foreach ([$from, $to] as $database) {
            $seen = [];
            $this->store->exportRows($database, $this->definitionOf($database, 'mst_reversed'), null, function (array $row) use (&$seen): void {
                $seen[] = $row['a'].':'.$row['b'];
            });
            $this->assertSame(['x:1', 'x:2', 'y:1', 'y:2'], $seen);
        }
    }

    #[Test]
    public function export_rowsはパスを渡さなければ書かず_空の表は0行と空文字の_s_h_a256_を返す(): void
    {
        $database = $this->newDatabase();

        $result = $this->store->exportRows($database, $this->definitionOf($database, 'mst_empty'));

        $this->assertSame(['row_count' => 0, 'sha256' => hash('sha256', '')], $result);
    }

    #[Test]
    public function export_rowsは書けないパスで例外を投げる(): void
    {
        $database = $this->newDatabase();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('行データを書けません');

        @$this->store->exportRows($database, $this->definitionOf($database, 'mst_empty'), '/nonexistent-dir/x.ndjson');
    }

    #[Test]
    public function round_trip_matchesは一致で真_ハッシュ_件数_表の過不足で偽になる(): void
    {
        $database = $this->newDatabase();
        $this->store->loadFolded(DB::connection('master'), $database, $this->folded());
        $connection = DB::connection('master');
        $tables = [];
        foreach ($this->databases->inspector->schemaDefinition($this->databases->connection(), $database) as $definition) {
            $result = $this->store->exportRows($database, $definition);
            $tables[] = ['name' => $definition['name'], 'row_count' => $result['row_count'], 'data_sha256' => $result['sha256']];
        }

        $this->assertTrue($this->store->roundTripMatches($connection, $database, $tables));

        $badHash = $tables;
        $badHash[0]['data_sha256'] = str_repeat('0', 64);
        $this->assertFalse($this->store->roundTripMatches($connection, $database, $badHash));

        $badCount = $tables;
        $badCount[0]['row_count']++;
        $this->assertFalse($this->store->roundTripMatches($connection, $database, $badCount));

        $this->assertFalse($this->store->roundTripMatches($connection, $database, array_slice($tables, 1)));

        $unknown = $tables;
        $unknown[0]['name'] = 'mst_unknown';
        $this->assertFalse($this->store->roundTripMatches($connection, $database, $unknown));
    }

    #[Test]
    public function load_ndjsonは書き出した行データを別の_d_bへ入れ_往復検査が一致する(): void
    {
        $source = $this->newDatabase();
        $this->store->loadFolded(DB::connection('master'), $source, $this->folded());
        $dir = sys_get_temp_dir().'/rowstore-'.bin2hex(random_bytes(4));
        mkdir($dir.'/data', 0777, true);

        try {
            $tables = [];
            $schemaTables = [];
            foreach ($this->databases->inspector->schemaDefinition($this->databases->connection(), $source) as $definition) {
                $result = $this->store->exportRows($source, $definition, $dir.'/data/'.$definition['name'].'.ndjson');
                $tables[] = ['name' => $definition['name'], 'row_count' => $result['row_count'], 'data_sha256' => $result['sha256']];
                $schemaTables[] = [
                    'name' => $definition['name'],
                    'data_columns' => array_values(array_diff(array_column($definition['columns'], 'name'), MasterRowStore::AUTO_COLUMNS)),
                ];
            }
            file_put_contents($dir.'/schema.json', json_encode(['tables' => $schemaTables]));
            $target = $this->newDatabase();

            $loaded = $this->store->loadNdjson(DB::connection('master'), $target, $dir.'/', $tables);

            $this->assertSame(['mst_item' => 2, 'mst_item__l10n' => 1], $loaded);
            $this->assertTrue($this->store->roundTripMatches(DB::connection('master'), $target, $tables));
        } finally {
            foreach (glob($dir.'/data/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($dir.'/data');
            @unlink($dir.'/schema.json');
            @rmdir($dir);
        }
    }

    #[Test]
    public function load_ndjsonは行データを開けなければ表名つきで投げる(): void
    {
        $target = $this->newDatabase();
        $dir = sys_get_temp_dir().'/rowstore-'.bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/schema.json', json_encode(['tables' => [['name' => 'mst_item', 'data_columns' => ['id']]]]));

        try {
            $this->store->loadNdjson(DB::connection('master'), $target, $dir, [['name' => 'mst_item', 'row_count' => 1, 'data_sha256' => 'x']]);
            $this->fail('RuntimeException になるはず');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('mst_item: ', $e->getMessage());
        } finally {
            @unlink($dir.'/schema.json');
            @rmdir($dir);
        }
    }

    #[Test]
    public function read_connectionは文字列で値を返し_設定が変わると作り直す(): void
    {
        $connection = $this->store->readConnection();

        $this->assertSame(MasterRowStore::READ_CONNECTION, $connection->getName());
        $this->assertSame('1', (string) $connection->selectOne('SELECT 1 AS n')->n);
        $this->assertIsString($connection->selectOne('SELECT 1 AS n')->n);
        $this->assertSame($connection, $this->store->readConnection());

        Config::set('database.connections.master.database', $this->originalMstDatabase);
        DB::purge('master');
        $this->assertNotSame($connection, $this->store->readConnection());
        $this->assertSame(
            $this->originalMstDatabase,
            config('database.connections.'.MasterRowStore::READ_CONNECTION.'.database'),
        );
    }
}

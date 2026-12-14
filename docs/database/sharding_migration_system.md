# シャーディング対応マイグレーションシステム

## 概要

トランザクションデータベース（`shard1`, `shard2`, ...）のシャーディングに対応したマイグレーションシステムです。設定ファイルでシャードノードを管理し、新しいシャードを追加すると自動的にマイグレーション対象に含まれます。

## アーキテクチャ

### 1. シャーディング設定 (`config/sharding.php`)

すべてのシャードノードを一元管理する設定ファイルです。

```php
<?php

return [
    'transaction' => [
        'prefix' => 'shard',
        
        'nodes' => [
            1 => 'shard1',
            2 => 'shard2',
            // 3 => 'shard3',  // 新しいシャードを追加する場合
        ],
    ],
];
```

### 2. カスタムArtisanコマンド

#### `shard:migrate`
すべてのシャードに対してマイグレーションを実行します（`ShardMigrateCommand`。`packages/nexus-core/src/Pitr/Commands/`）。

**使用例:**
```bash
# 通常のマイグレーション実行
php artisan shard:migrate

# 本番環境で実行（確認なし）
php artisan shard:migrate --force

# すべてのテーブルを削除して再作成（開発環境のみ）
php artisan shard:migrate --fresh --force
```

**オプション:** `--fresh` `--force` `--seed` `--step`。`--database` `--path` `--pretend` `--refresh` は無い。接続とパスは固定で、シャードの一覧は `DB_SHARD_COUNT`、パスは `packages/*/database/migrations/shard` と `api/database/migrations/shard` から決まる。SQL の確認や 1 つのシャードだけに流したいときは、末尾の「特定のシャードでのみエラーが発生」の手順で `migrate` を直接呼ぶ（`--path` はパッケージ側（`packages/*/database/migrations/shard`）も並べて渡す（`ShardMigrationPaths::find()` が返す一覧と同じ））。

**動作:**
1. シャード接続名のリストを取得
2. 各シャードに対して順番に`migrate`（`--fresh` なら`migrate:fresh`）を実行
3. `shard`ディレクトリのマイグレーションを使用
4. いずれかのシャードで失敗したらそこで止めて失敗終了

#### `shard:status`
すべてのシャードのマイグレーション状態を確認します。

**使用例:**
```bash
# すべてのシャードのステータスを表示
php artisan shard:status

# 特定のシャードのみ表示
php artisan shard:status --database=shard1

# 未実行のマイグレーションのみ表示
php artisan shard:status --pending
```

#### `shard:rollback`
すべてのシャードで最後のマイグレーションをロールバックします。

**使用例:**
```bash
# 最後のバッチをロールバック
php artisan shard:rollback

# 最後の3ステップをロールバック
php artisan shard:rollback --step=3

# 本番環境で実行（確認なし）
php artisan shard:rollback --force
```

### 3. マイグレーションファイルの書き方

#### ✅ 正しい書き方

通常のLaravelマイグレーションと同じように記述します。コマンドが自動的に各シャードに対して実行します。

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trx_example', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sys_player_id');
            $table->string('name');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trx_example');
    }
};
```

#### ❌ 間違った書き方（古い方式）

マイグレーションファイル内で`foreach`ループを使って複数の接続を処理しないでください。

```php
// ❌ これは動作しません
protected $connections = ['shard1', 'shard2'];

public function up(): void
{
    foreach ($this->connections as $connection) {
        Schema::connection($connection)->create('table_name', function (Blueprint $table) {
            // ...
        });
    }
}
```

**理由:**
- `shard:migrate`コマンドが各シャードに対して個別にマイグレーションを実行します
- マイグレーションファイル内でループすると、すべてのシャードに対して二重に実行されます
- 結果として「テーブルが既に存在する」エラーが発生します

### 4. シーダーの動的対応

`TrxPlayerSeeder`などのシーダーも設定ファイルからシャード接続を取得するように更新されています。

```php
class TrxPlayerSeeder extends Seeder
{
    protected function getConnections(): array
    {
        return ShardMapper::allShardConnections();
    }

    public function run(): void
    {
        $connections = $this->getConnections();
        // ...
    }
}
```

## 新しいシャードの追加手順

### 1. シャーディング設定を更新

`config/sharding.php`にノードを追加:

```php
'nodes' => [
    1 => 'shard1',
    2 => 'shard2',
    3 => 'shard3',  // 新しく追加
    4 => 'shard4',  // 新しく追加
],
```

### 2. データベース接続設定を追加

`config/database.php`に接続設定を追加:

```php
'connections' => [
    // ... 既存の設定 ...
    
    'shard3' => [
        'driver' => 'mysql',
        'host' => env('DB_TRX3_HOST', 'db-trx3'),
        'port' => env('DB_TRX3_PORT', '3306'),
        'database' => env('DB_TRX3_DATABASE') ?: env('APP_NAME', 'laravel') . '-' . env('APP_ENV', 'local') . '-trx3',
        'username' => env('DB_TRX3_USERNAME', 'root'),
        'password' => env('DB_TRX3_PASSWORD', 'root'),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
        'engine' => null,
    ],
    
    'shard4' => [
        'driver' => 'mysql',
        'host' => env('DB_TRX4_HOST', 'db-trx4'),
        'port' => env('DB_TRX4_PORT', '3306'),
        'database' => env('DB_TRX4_DATABASE') ?: env('APP_NAME', 'laravel') . '-' . env('APP_ENV', 'local') . '-trx4',
        'username' => env('DB_TRX4_USERNAME', 'root'),
        'password' => env('DB_TRX4_PASSWORD', 'root'),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
        'engine' => null,
    ],
],
```

### 3. 環境変数を設定

`.env`ファイルに追加:

```env
# Transaction Database - Node 3
DB_TRX3_HOST=db-trx3
DB_TRX3_PORT=3306
DB_TRX3_DATABASE=nexus-local-trx3
DB_TRX3_USERNAME=root
DB_TRX3_PASSWORD=root

# Transaction Database - Node 4
DB_TRX4_HOST=db-trx4
DB_TRX4_PORT=3306
DB_TRX4_DATABASE=nexus-local-trx4
DB_TRX4_USERNAME=root
DB_TRX4_PASSWORD=root
```

### 4. Docker Composeを更新（ローカル開発環境の場合）

`docker-compose.yml`にデータベースコンテナを追加:

```yaml
services:
  # ... 既存のサービス ...
  
  db-trx3:
    image: mysql:latest
    container_name: db-trx3
    environment:
      MYSQL_ROOT_PASSWORD: ${MYSQL_ROOT_PASSWORD}
    ports:
      - "63262:3306"
    volumes:
      - db_trx3_data:/var/lib/mysql
    networks:
      - local-network

  db-trx4:
    image: mysql:latest
    container_name: db-trx4
    environment:
      MYSQL_ROOT_PASSWORD: ${MYSQL_ROOT_PASSWORD}
    ports:
      - "63263:3306"
    volumes:
      - db_trx4_data:/var/lib/mysql
    networks:
      - local-network

volumes:
  # ... 既存のボリューム ...
  db_trx3_data:
    driver: local
  db_trx4_data:
    driver: local
```

### 5. コンテナを起動

```bash
docker compose up -d db-trx3 db-trx4
```

### 6. マイグレーション実行

```bash
php artisan shard:migrate
```

これで、新しいシャード（`shard3`, `shard4`）が自動的にマイグレーション対象に含まれます。

## システムデータベース連携

シャード割り当てはシステムデータベース（`sys`）で管理されます。

### `sys_sharding_node`テーブル
シャードノードの定義

| カラム | 型 | 説明 |
|--------|-----|------|
| id | bigint | ノードID |
| node_no | int | ノード番号（1, 2, 3...） |
| connection_name | varchar | 接続名（shard1, shard2...） |

### `sys_sharding_node_player`テーブル
プレイヤーとシャードの割り当て

| カラム | 型 | 説明 |
|--------|-----|------|
| sys_player_id | bigint | プレイヤーID |
| sys_sharding_node_id | bigint | 割り当てられたノードID |

## ディレクトリ構造

```
api/
├── app/Console/Commands/
│   └── ShardStatusCommand.php         # ステータス確認コマンド（shard:status）
├── config/
│   ├── sharding.php                   # シャーディング設定
│   └── database.php                   # データベース接続設定
└── database/
    ├── migrations/
    │   ├── trx/                       # トランザクションDB用マイグレーション
    │   │   ├── README.md              # マイグレーション作成ガイド
    │   │   ├── 2026_01_01_000001_create_game_tables.php
    │   │   └── ...
    │   ├── system/                    # システムDB用マイグレーション
    │   ├── master/                    # マスターDB用マイグレーション
    │   └── log/                       # ログDB用マイグレーション
    └── seeders/
        └── TrxPlayerSeeder.php        # 動的シャード対応シーダー
```

## ベストプラクティス

### マイグレーション作成時

1. **適切なディレクトリに配置**
   - シャードDB（trx と log のテーブル）用: `database/migrations/shard/`
   - システムDB用: `database/migrations/system/`
   - マスターDB用: `database/migrations/master/`

2. **通常のLaravel形式で記述**
   - `Schema::create()` を直接使用
   - `Schema::connection()` は使用しない（コマンドが自動設定）

3. **命名規則を守る**
   - 日付_時刻_処理内容.php
   - 例: `2026_07_14_123456_create_trx_example_table.php`

### 本番環境デプロイ時

1. **事前確認**
   ```bash
   # Pending状態のマイグレーションを確認
   php artisan shard:status --pending
   ```

2. **本番実行**
   ```bash
   # 本番環境で実行
   php artisan shard:migrate --force
   ```

3. **実行後確認**
   ```bash
   # すべてのシャードでマイグレーションが完了したか確認
   php artisan shard:status
   ```

### ロールバック時

```bash
# 最後のバッチをロールバック
php artisan shard:rollback --force

# ステータス確認
php artisan shard:status
```

## トラブルシューティング

### エラー: "Migration table not found"

**原因:** マイグレーションテーブルが作成されていません。

**解決策:**
```bash
php artisan migrate:install --database=shard1
php artisan migrate:install --database=shard2
# または
php artisan shard:migrate
```

### エラー: "Table already exists"

**原因:** マイグレーションファイル内で`foreach`ループを使用している可能性があります。

**解決策:** マイグレーションファイルを通常のLaravel形式に修正してください。

### 特定のシャードでのみエラーが発生

**確認方法:**
```bash
# 特定のシャードのステータス確認
php artisan migrate:status --database=shard1

# 特定のシャードで直接マイグレーション実行
php artisan migrate --database=shard1 \
  --path=database/migrations/shard \
  --path=../packages/nexus-core/database/migrations/shard   # packages/*/database/migrations/shard を全部並べる（--path は base_path 基準。api/ が基準なら ../packages/...）
```

## まとめ

このシステムにより、以下が実現されます:

- ✅ 設定ベースのシャード管理（コードの変更不要）
- ✅ 新しいシャード追加時の自動対応
- ✅ すべてのシャードに対する一括マイグレーション
- ✅ 個別シャードのステータス確認
- ✅ エラーハンドリングと詳細なログ出力

新しいシャードを追加する際は、設定ファイル（`config/sharding.php`）を更新するだけで、既存のマイグレーションやシーダーが自動的に対応します。

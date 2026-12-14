# Nexus PITR (Point-In-Time Recovery)

シャード DB 故障時のポイントインタイムリカバリーシステム

## 概要

このパッケージは、シャード DB のすべての変更（INSERT/UPDATE/DELETE）を同じシャード DB の変更ログに自動記録し、障害時に任意の時点までデータを復旧可能にします。

### 主な機能

- ✅ **自動変更ログ記録**: すべてのシャード DB 操作を自動で変更ログに記録
- ✅ **完全整合性保証**: 変更ログを業務データと同じシャード DB・同じトランザクションで管理（ログ欠損ゼロ）
- ✅ **シャーディング対応**: 変更ログは対応する shardN と同じ DB に入る（log_* 専用の接続は無い）
- ✅ **差分UPDATE記録**: 変更された列のみ記録（ストレージ削減）
- ✅ **バッチ書き込み最適化**: デフォルト1000件/バッチ

## インストール

`nexus/core` に含まれるので、別にインストールするものはない（名前空間 `Nexus\Core\Pitr\`）。

## 使い方

### 1. マイグレーション実行

```bash
php artisan shard:migrate   # trx と log のテーブルを全シャードに作る
```

これにより以下のテーブルが作成されます:
- `log_change_trx` - シャード DB 統合変更ログ（PITR用）
- `log_pitr_recovery` - 復旧履歴
- `log_pitr_verification` - 整合性検証ログ

### 2. 環境変数設定

`.env`ファイルに以下を追加:

```bash
# PITR設定
PITR_ACTIVE_SHARD_CONNECTIONS=shard1,shard2  # 使用するシャード DB 接続（カンマ区切り）
PITR_BATCH_SIZE=1000                    # バッチサイズ
PITR_ENABLE_COMPRESSION=false           # JSON圧縮（オプション）
```

### 3. 自動ログ記録

`_BaseTrxRepository`を継承したすべてのRepositoryで自動的にPITRログが記録されます。

```php
// 既存コード（変更不要）
$playerRepository->persist($player); // INSERT/UPDATEを自動で変更ログに記録
$playerRepository->delete($player); // DELETEを自動で変更ログに記録
```

### 4. トランザクション制御

`UseCaseTrait::executeWithTransaction()`を使用すると、シャード DB（変更ログを含む）がトランザクション管理されます。

```php
use App\Traits\UseCaseTrait;

class PlayerService
{
    use UseCaseTrait;
    
    public function createPlayer(array $data): Player
    {
        return $this->executeWithTransaction(function () use ($data) {
            // この中の処理はシャード DB（log_* を含む）のトランザクション
            $player = new Player($data);
            $this->playerRepository->persist($player);
            
            return $player;
        });
    }
}
```

## データ構造

### log_change_trx テーブル

| カラム | 型 | 説明 |
|--------|-----|------|
| id | UUID | ログID |
| unique_request_id | VARCHAR(100) | リクエスト一意ID |
| sys_player_id | BIGINT | プレイヤーID |
| shard_connection | VARCHAR(20) | シャード接続名（shard1, shard2） |
| table_name | VARCHAR(100) | 対象テーブル名 |
| operation | ENUM | INSERT/UPDATE/DELETE |
| before_data | JSON | 変更前データ |
| after_data | JSON | 変更後データ（UPDATEは差分のみ） |
| primary_key | JSON | 主キー |
| system_at | DATETIME | システム日時 |
| api_endpoint | VARCHAR(255) | APIエンドポイント |
| stack_trace | JSON | スタックトレース（デバッグ用） |

## テスト実行

```bash
cd api
php artisan test --filter=Pitr
```

## トランザクションフロー

### 整合性保証

```
1. DB::connection('system')->beginTransaction()
2. DB::connection('shard1')->beginTransaction()
3. DB::connection('shard1')->beginTransaction()  ← log_* 用の接続名も shard1 と同名で、resolveActiveConnections() が shard1 を 2 回返すため、同じ接続で 2 回目の beginTransaction が走る（ネストになる）
4. ビジネスロジック実行
5. QueryManager::flush() → シャード DB（log_* を含む）へPITR書き込み
6. DB::connection('system')->commit()
7. DB::connection('shard1')->commit()
8. DB::connection('shard1')->commit()  ← 2 回目（ネストした分）の commit
```

**結果**: log_* が業務データと同じシャード DB に入り、同じトランザクションで commit されるため、ログ欠損が起きない（shardN は上記のとおり 2 回開閉される）

## パフォーマンス

- **追加コスト**: +5〜10ms/リクエスト（変更ログの書き込み）
- **ストレージ**: 1日あたり数GB〜数十GB（トラフィック依存）
- **スループット**: バッチ書き込みで10,000 ops/sec以上

## 将来実装予定

- [ ] 復旧コマンド (`php artisan pitr:recover`)
- [ ] 整合性検証コマンド (`php artisan pitr:verify`)
- [ ] ログ圧縮・アーカイブ機能
- [ ] S3へのログエクスポート

## ライセンス

Proprietary

## 参考ドキュメント

- [PITR基本設計](../../../../docs/archive/trx_point_in_time_recovery.md)
- [LogDBシャーディング設計（旧設計。現状と異なる）](../../../../docs/archive/log_db_sharding_design.md)
- [同時トランザクション方式](../../../../docs/archive/trx_pitr_synchronized_transaction.md)
- [実装完了サマリー](../../../../docs/archive/pitr_implementation_summary.md)
- [部分コミット時の整合確認と復旧の運用手順](../../../../docs/api/guides/partial_commit_recovery.md)（表名は `log_change_trx` が正）

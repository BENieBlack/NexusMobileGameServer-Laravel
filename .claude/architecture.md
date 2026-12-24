# アーキテクチャ

新しいAPI・コンテキスト・パッケージを追加するとき、コンテキストやパッケージをまたぐ依存を書くとき、トランザクションや例外の流れを追うときに読む。
各クラスの書き方は [coding-standards.md](./coding-standards.md)、命名は [naming-conventions.md](./naming-conventions.md)、DB規約は [database.md](./database.md)、APIの入出力形式は [api.md](./api.md)。

## 1. 全体像

```
tool/ (運営ツール, Laravel)          api/ (ゲームAPI, Laravel)
  │ packages を使わない              │ composer の path リポジトリで packages/* を読み込む
  │                                  ▼
  │                         packages/nexus-* (汎用実装。App\ を参照しない)
  ▼                                  │
 admin / tool DB ・ mst / sys / shardN DB ◀┘
```

- `api/` … クライアント向けAPI。ゲーム固有の処理は `api/app` に置く
- `packages/` … 他タイトルへ持ち出せる汎用実装。基盤（`nexus-core*`, `nexus-tidb`, `nexus-maintenance`）とドメイン（`nexus-guild`, `nexus-vip` など）に分かれる
- `tool/` … 運営ツール。packages には依存せず、自前のモデル・Repository で各DBに接続する。詳細は [tool.md](./tool.md)

## 2. リクエストの流れ

`POST /api/unit/level_up` を例にたどる。

```
Middleware        ResolveLanguage, CheckMasterHash（api グループ全体）
                  → maintenance → auth.token → idempotency（routes/api.php のグループ）
Controller        App\Http\Controllers\UnitController::levelUp
UseCase           App\Domain\Unit\UseCases\LevelUpUseCase::exec
Service           App\Domain\Unit\Services\UnitLevelService / Item\Contracts\ItemInventoryInterface
Repository        App\Repositories\Shard\TrxUnitRepository::setModel
QueryManager      Nexus\Core\UnitOfWork\Persistence\QueryManager（コミット直前に一括実行）
```

1. `auth.token`（`NexusSecurity\Middleware\VerifyAccessToken`）がトークンを検証し、`ApiSession` にプレイヤーIDを載せる（8節）
2. Controller は `_BaseController::execute()` のコールバック内で、Request から値を取り出して UseCase の `handle()` にスカラーで渡し、その結果をそのまま返す。`handle()` は自分専用の Response（`App\Domain\Unit\Responses\LevelUpResponse` など）を API の形に整形して返し、`execute()` が JSON にする
3. UseCase は `validation()` で事前チェックしてから `executeWithTransaction()` 内で Service を呼ぶ。戻り値は `Domain/Unit/Responses/LevelUpResponse`
4. Service は Repository の `selectById()` で読み、`setModel()` で変更をキューに積む
5. callback が返ると QueryManager がキューを一括実行し、全接続をコミットする（7節）
6. 例外は `execute()` が捕まえてエラーレスポンスにする（9節）

### Responseの合成はControllerの責務

Serviceは Response を返さない。UseCaseの戻り値は次のいずれか（`execute()` に渡すコールバックが Response を返す）。

- パッケージのDTO、またはその配列（例: `NexusGuild\DataTransferObjects\GuildApply`）
- Eloquentモデル、またはそのCollection（既存モデルで足りる場合）
- 複数の値を分けて返せない場合に限り `app/Domain/{Context}/DataTransferObjects/{Name}Result`（最後の手段。判断は `coding-standards.md` の「DTO / Result」）
- 返す値が無ければ `void`

`app/Domain` から `App\Http` を参照すると `ModuleBoundaryTest` が落ちる。`execute()` はコールバックが `App\Domain\_BaseResponse` 以外を返すと `LogicException` にする。

## 3. ディレクトリ構成

### api/app

```
Adapters/{Context}/       Model → パッケージDTO の変換（static toDto()）
Console/Commands/         artisan コマンド
Domain/
  _BaseUseCase.php
  {Context}/
    UseCases/             *UseCase（入口は handle()）
    Services/             *Service、パッケージ契約を実装する *Adapter（ItemGranterAdapter など）
    Contracts/            他コンテキストへの公開API（4節）
    Responses/            UseCase ごとの *Response（handle() の戻り値。App\Domain\_BaseResponse を継承）
    DataTransferObjects/  Result の置き場（最後の手段。作る条件は coding-standards.md）
    Constants/            *Const
    Listeners/            ドメインイベントの受け手（5節）
    Support/              *ExceptionTranslator など、コンテキスト内の補助
    Handlers/ Traits/     必要なコンテキストだけ
  Common/Constants/       全コンテキストから参照してよい共有定数
Exceptions/               GameException 系と GameErrorCode / InfraErrorCode
Http/
  Controllers/            _BaseController を継承
  Middleware/             CheckMaintenance, CheckMasterHash, ResolveLanguage, VerifyAdminToken
  Requests/{Context}/     _BaseRequest を継承
Models/{Master,System,Shard}/ Eloquent モデル（基底は nexus-core の _BaseMst 等）
Persistence/ApiSession.php
Providers/AppServiceProvider.php        基盤（認証・版・セッション・共通設定）
Providers/RepositoryServiceProvider.php  Repository の bind
Providers/DomainServiceProvider.php      パッケージ契約・公開APIのバインド、イベント登録
Repositories/{Master,System,Shard}/    *Repository と、パッケージ契約を実装する *RepositoryAdapter
Traits/                   UseCaseTrait, CompositePrimaryKeyTrait, RequiresAuthenticationTrait
```

認証などの横断処理（トークン検証・署名検証・レート制限・冪等性）は `packages/nexus-core-security` の Middleware が担い、`api/bootstrap/app.php` でエイリアス登録している。

### packages/nexus-*/src

パッケージごとに必要なものだけを持つ: `Services/`、`Repositories/` か `Contracts/`（api 側に実装させる契約、6節）、`DataTransferObjects/`、`ValueObjects/`、`Events/`（5節）、`Exceptions/`、`*ServiceProvider.php`。

基盤パッケージの役割:

| パッケージ | 役割 |
|---|---|
| `nexus-core` | Model/Repository の基底（`_BaseModel`, `_BaseTrxRepository` 等）、`CustomCollection`、`ClockUtility`、`ErrorResponse` |
| `nexus-core` の `UnitOfWork`（`Nexus\Core\UnitOfWork\`） | `QueryManager`、`UsesUnitOfWork`、`PlayerSessionResolverInterface` |
| `nexus-core-security` | 認証・署名・レート制限・冪等性の Middleware、Slack通知 |
| `nexus-core-auth` / `nexus-core-billing` | トークン発行・検証 / App Store・Google Play の課金連携 |
| `nexus-core` の `Pitr`（`Nexus\Core\Pitr\`） | trx の変更ログ（PITR）、`ShardMapper`、`shard:migrate`（シャードのマイグレーション） |
| `nexus-tidb` | TiDBモードの切り替え（`TidbMode`） |
| `nexus-core` の `ResourceDelivery`（`Nexus\Core\ResourceDelivery\`） | 報酬配布。`ResourceDeliveryService` に `ResourceDeliveryHandlerInterface` 実装を登録する。通貨の付与は `CurrencyGranterInterface`（実装は nexus-wallet） |

## 4. モジュール境界と公開API

`app/Domain/{Context}` と `packages/nexus-*` をそれぞれモジュールとみなし、境界をまたぐ依存を `ModuleBoundaryTest` で検出する。

- コンテキストは他コンテキストの `App\Domain\{Other}\Contracts\` だけを参照できる。`Services/` などの内部は参照しない。例外は共有領域の `Common`
- `app/Domain` から `App\Http` を参照しない
- ドメインパッケージ（基盤パッケージ以外）から `Illuminate\Database` / `Illuminate\Support\Facades` / `Illuminate\Http` を参照しない
- 既存違反の許可リスト（ベースライン）は現在すべて空

他のコンテキストの処理をその場で呼ぶ必要があるとき（結果や「足りない」例外が要るとき）は、相手が `Contracts/` に置いたインターフェースを使う。

| 公開API | 実装 | 使う側 |
|---|---|---|
| `Item\Contracts\ItemInventoryInterface` | `ItemService` | 装備・ユニットの強化、ガチャ・交換所のコスト、課金パック |
| `InAppPurchase\Contracts\DiamondBalanceInterface` | `InAppPurchaseDiamondBalanceService` | ガチャ・交換所のコスト |
| `Sharding\Contracts\ShardAssignerInterface` | `ShardAssignmentService` | サインアップ |
| `Equipment\Contracts\EquipmentExperienceInterface` | `EquipmentLevelService` | 経験値の配布 |
| `Unit\Contracts\UnitExperienceInterface` | `UnitLevelService` | 経験値の配布 |

- 公開APIには、他のモジュールが実際に使うメソッドだけを載せる
- 実装との対応は `DomainServiceProvider::register()`（Repository は `RepositoryServiceProvider`） で `bind` する
- 結果を待たずに「起きたこと」を伝えるだけなら、次のドメインイベントを使う

## 5. ドメインイベント

あるコンテキストの出来事に別のコンテキストが反応するときは、直接Serviceを呼ばずにドメインイベントでつなぐ。発行側は受け手を知らないので、受け手を増やしても発行側を変えずに済む。

- イベントクラスは発行側のパッケージの `Events/` に置き、`public readonly` の値だけを持つ（例: `NexusLevel\Events\PlayerLeveledUp`）
- 発行側は `Illuminate\Contracts\Events\Dispatcher` をコンストラクタで受け取り `dispatch()` する。`event()` ヘルパーやFacadeは使わない（パッケージのテストで差し替えられなくなる）
- 受け手は受け手側コンテキストの `app/Domain/{Context}/Listeners/` に置き、`DomainServiceProvider::boot()` で `Event::listen()` する
- 受け手は同期で処理する（`ShouldQueue` にしない）。発行元と同じUnitOfWorkに書き込み、同じトランザクションで確定させるため
- 例外は**ログイン中プレイヤー以外の行を書く**受け手（通知の受け手など）。相手のシャードは発行元のトランザクションに含まれないため、受け手は同期で受けて、書き込みは `afterCommit()` を付けたキューのジョブへ渡す（`app/Domain/Notification/Listeners/` → `app/Domain/Notification/Jobs/`）。ロールバックされた操作の通知は送られない。相手のシャードは `ApiSession::resolveConnectionNameForPlayer()` で引く

```php
// packages/nexus-level/src/Services/PlayerLevelService.php（発行側）
$this->events?->dispatch(new PlayerLeveledUp($sysPlayerId, $beforeLevel, $afterLevel));

// api/app/Domain/Stamina/Listeners/RecoverStaminaOnPlayerLevelUp.php（受け手）
public function handle(PlayerLeveledUp $event): void { ... }
```

現在の発行元は `PlayerLeveledUp`（nexus-level）、`VipLevelUpEvent`（nexus-vip）、`UnitLeveledUp`（nexus-core の `Resource`。`UnitLevelService::onLevelUp()` が発行し、`Mission\Listeners\RecordMissionProgressOnUnitLevelUp` がミッションの進捗として数える）、`FriendApplySent` / `FriendApplyAccepted`（nexus-friend）、`GuildApplySent` / `GuildApplyAccepted` / `GuildApplyRejected` / `GuildMemberLeft`（nexus-guild）。フレンド・ギルドのイベントは `Notification\Listeners\NotifyOn*` が相手への通知にする。

## 6. パッケージとアプリの境界

packages から `App\` を参照しない（`PackageIndependenceTest`）。永続化などアプリに依存する処理は、パッケージ側がインターフェースを定義し、api 側が実装してコンテナでバインドする。

```
packages/nexus-guild/src/Repositories/GuildRepositoryInterface      ← 契約（パッケージ）
api/app/Repositories/System/GuildRepositoryAdapter                      ← 実装（System/Master/Shard の該当ディレクトリ）
api/app/Adapters/Guild/GuildAdapter::toDto()                         ← Model → パッケージDTO の変換
api/app/Providers/{Repository,Domain}ServiceProvider                               ← bind(契約, 実装)
```

- 契約の置き場所はパッケージにより `Repositories/*RepositoryInterface` か `Contracts/*Interface`
- Repository 以外の契約（`Nexus\Core\ResourceDelivery\Contracts\ItemGranterInterface` など）の実装は `app/Domain/{Context}/Services/*Adapter` に置く
- `*RepositoryAdapter` の中に private/protected の変換メソッド（`*toDto*` / `Convert*`）を書かず、`App\Adapters` に委譲する（`ConverterLocationTest`）。`App\Adapters` 配下のクラスは `public static function toDto(` を持つ
- パッケージ例外はゲーム固有のエラーコードを知らない。api 側で変換する（9節）

### パッケージの層

パッケージはなるべく着脱できるようにする。パッケージを3つの層に分け、依存してよい向きを決める（`PackageLayerTest`）。

| 層 | パッケージ | 依存してよいもの |
|---|---|---|
| foundation（土台） | nexus-core（リソース `Resource`、報酬配布 `ResourceDelivery`、書き込みの仕組み `UnitOfWork`、変更ログ `Pitr` を含む）、nexus-core-security、nexus-core-auth、nexus-tidb | foundation |
| platform（ゲーム共通の部品） | nexus-notification、nexus-mailbox | foundation、platform（循環なし） |
| feature（機能） | 上記以外（gacha、trade、mission、login、reward-track、chat、event、friend、guild、vip、wallet など） | foundation、platform。**feature 同士は依存しない** |

- アプリが `nexus-core`（foundation）に依存するのは前提。着脱の対象は、foundation 以外
- feature は、他の feature が壊れずに外せる。feature 同士でやり取りが要るときは、消費する側のパッケージに契約（インターフェース）を定義し、api/app の Adapter で実装する（`TradeCostPayerInterface` が見本）。起きたことの通知は、ドメインイベント（5節）
- どのタイトルでも外せない仕組みは、`nexus-core` に含める。報酬（リソース）を配る仕組み（`Nexus\Core\Resource\`、`Nexus\Core\ResourceDelivery\`）、書き込みをまとめて実行する仕組み（`Nexus\Core\UnitOfWork\`）、trx の変更ログ（`Nexus\Core\Pitr\`）がそれにあたる。通貨の付与は、`nexus-core` が契約 `CurrencyGranterInterface` を定義し、`nexus-wallet` が実装する（`nexus-core` が `nexus-wallet` に依存すると循環するため）。`nexus-wallet` は feature で、外すと通貨の付与（`CurrencyGranterInterface`）だけが使えなくなる。`nexus-core` は壊れない
- platform は、feature が使う共通の部品（通知、メールボックス）。一緒に入れる前提で、feature が依存してよい
- 使っているパッケージは、必ず `composer.json` の `require` に宣言する（`"nexus/<名前>": "@dev"`）。単体で入れたときに動くようにするため。宣言のずれと循環は `PackageLayerTest` が検出する
- 新しいパッケージを足したら、`PackageLayerTest` の `LAYERS` に層を書く

### イベントの期間の上書き

`mst_event_content` に登録されたコンテンツ（ガチャ・ミッション・交換所・ログインボーナス・リワードトラック・ランキング）は、自身の `start_at` / `end_at` ではなく、イベントの期間で判定される。設計は `docs/api/features/event_platform_design.md`。

- 各機能のパッケージは `nexus-event` を知らない。api 側が、マスターを読む境界（`*RepositoryAdapter` など）で、`NexusEvent\Services\EventPeriodResolver` を使って期間を差し替えて返す。パッケージの判定ロジックは変えない
- DTO を返す機能（ミッション・交換所）は `withPeriod()` で複製する。配列を返す機能（リワードトラック）は、行の `start_at` / `end_at` を書き換える。ガチャは `GachaValidationService::validateGachaPeriod()` が、判定の入口で使う
- 子の `end_at` に使う時刻は、種別で決まる（`NexusEvent\Constants\EventContentType::usesExchangeEndAsEndAt()`）。交換所とミッションは `exchange_end_at`、それ以外はイベントの `end_at`
- コンテンツがイベントに入っていなければ（`resolve()` が `null`）、今までどおり自身の期間で判定する。ログインボーナスの通常（`daily`）は、入っていなければ期間を見ない
- 期間を SQL の `where` で絞らない。イベントの期間は SQL では表せないため、上書きした後に PHP（`ClockUtility::isWithin()`）で判定する
- 新しい機能の期間をイベントで上書きしたいときは、`EventContentType` に種別を足し、その機能のマスター読み取りで上書きして、`tests/Feature/Event/EventPeriodOverrideTest.php` にテストを足す

## 7. UnitOfWork とトランザクション

書き込みは即時に実行せず、Repository がキューに積み、UseCase のトランザクション終盤で一括実行する。

- 書き込みは Repository の `setModel()` / `softDeleteModel()` / `hardDeleteModel()` だけ。`app/Repositories/{Shard,System}/_Base*Repository` は `Nexus\Core\UnitOfWork\Traits\UsesUnitOfWork` を使い、初回の書き込みで自身を QueryManager に登録する
- Model の `save()` / `update()` / `delete()` / `forceDelete()` は `_BaseModel` が `DirectWriteNotAllowedException` で拒否する（テスト中は許可）。Master は読み取り専用で `MasterDataReadOnlyException`
- Shard の中は、Trx 系（更新する状態。接頭辞 `Trx`、基底 `_BaseTrx`）と Log 系（追記のみの記録。接頭辞 `Log`、基底 `_BaseLog`）を、クラス名の接頭辞と基底で区別する。ディレクトリは DB 単位（System / Master / Shard）で分け、trx と log は同じシャード DB なので同居させる。
- QueryManager、ApiSession、Shard（Trx 系・Log 系）と System の Repository は `scoped` バインドで、リクエスト内では同じキュー・キャッシュを共有する

`App\Traits\UseCaseTrait::executeWithTransaction()`（`_BaseUseCase` が use）の流れ:

```
1. beginTransaction（対象は下の「トランザクションの対象範囲」。system ＋ 自分の shard ＋ 宣言した接続。TiDB だけ sys と全シャード shard1..N〔N は config('database.pitr.active_shard_connections')〕）
2. callback 実行（読み取り + Repository へのキューイング）
3. QueryManager::flush()       … INSERT / UPDATE / DELETE をバッチ実行し、trx の変更ログ（PITR）を書く
4. QueryManager::execAllLogs() … log_* と課金ログを同じトランザクションで INSERT
5. BEGIN した全接続を commit。どこかで例外が出たら BEGIN した全接続を rollBack して再送出
```

- トランザクションは callback より前に開始する。callback 内の読み取りもトランザクション内で行われる
- log_* テーブルは対応する shardN と同じDBに入る（`Nexus\Core\Pitr\Logger\ShardMapper::resolveLogConnection()`）。独立した log 接続は無い
- sys_player だけ個別INSERTで採番し、他はバッチINSERT
- INSERT で採番されたIDを callback 内で直後に使う必要があるときだけ `flushQueue()` でキューを先に流す
- 使い分け:
  - 読み取りだけ → `executeReadOnly(fn () => ...)`。BEGIN/COMMIT を張らず（全接続の往復を省く）、callback の戻り値をそのまま返す。複数の SELECT のスナップショットは揃わないので、表示用の読み取りに使う
  - 書き込み・行ロック（`selectXxxForUpdate`）→ `executeWithTransaction()`
  - 課金（`_BaseBuyUseCase`）も、購入処理・VIP ポイント・課金ログを 1 つの `executeWithTransaction()` で包む（外部 API のレシート検証だけトランザクションの外）。別の仕組みは持たない。`WalletItemMigrator` は自前の `DB::connection()->transaction()` を張る（外側が BEGIN 済みの接続なら入れ子になる）
- `executeReadOnly()` は誤用を検知する。callback の後で QueryManager に未実行の書き込みが積まれていたら（`QueryManagerInterface::hasPendingWrites()`）、キューを捨てたうえで、非本番は `LogicException`、本番は例外にせず `Log::error` を出す（`executeWithTransaction()` の updated_resources 返し忘れの検知と同じ環境判定）。callback が例外を投げた場合もキューを捨てて、例外はそのまま伝える。行ロックは、トランザクションが無いので `assertInTransactionForLock()` が例外にする
- 検知できるのは QueryManager に積む書き込みだけ。`DB::table()` の直接書き込み・Eloquent の直接保存・Redis/Cache への書き込み・ジョブ/イベントの発行は検知しない。読み取り専用の中でこれらを呼ばない。例外時に書き込みが積まれていた場合も、捨てて `Log::warning` を 1 回出し、元の例外を再送出する
- api-trace では `executeReadOnly()` は `transaction` 区間を作らない

#### トランザクションの対象範囲

`executeWithTransaction()` が BEGIN・COMMIT・ROLLBACK する接続は、system ＋ ApiSession にプレイヤーがいればその shard ＋ `#[TransactionConnections('shardN')]`（`App\Domain\TransactionConnections`。UseCase クラスに付ける）で宣言した接続に絞る。順序はこのとおりで、COMMIT・ROLLBACK も同じ順。プレイヤー不明（認証前・コンソール）は system のみ。**TiDB のときだけ絞り込みの対象外**で、system と全 shard を BEGIN する（決定。設計 9 節 9）。設計は `docs/design/write-transaction-shard-narrowing.md`（2026-12-13 改定で、フラグによる `all`/`detect`/`narrow` の切り替えは廃止し、この挙動に固定した）。

- 宣言外の接続へ書こうとすると（`flush()` / `execAllLogs()` の DML の前に検出）、**本番・非本番の区別なく常に `LogicException`**（BEGIN 済みの全接続をロールバック。DML は出ない）。宣言が要る UseCase は、`LogicException` が出たら `#[TransactionConnections]` を付けるか、設計変更として直す（他プレイヤーの shard へ同期的に書くのは、まず別機能として設計する）
- sign_up は BEGIN の時点でプレイヤーが不明なので、shard を割り当てて `ApiSession::setSysPlayerId()` した直後に `beginPlayerShard()`（`UseCaseTrait`）でその shard の BEGIN を足す（意図した後追い BEGIN。宣言外ではない）。割り当て前に呼ぶと `LogicException`
- 後追いで BEGIN した接続があると、`afterCommit()` のジョブ（通知など）の発火が最後の commit より前になりうる（Laravel は dispatch 時点で最後に BEGIN した接続の commit で発火する）。後追い BEGIN の前に dispatch したジョブが対象。通知を発行する UseCase は、宣言が要る接続を `#[TransactionConnections]` で先に宣言する（BEGIN が callback より前になる）。sign_up は通知を発行しないため影響しない
- 検出できるのは `flush()` / `execAllLogs()` 経由の書き込みだけ。`DB::connection()` の直接書き込み・Eloquent の直接保存・通知ジョブ（afterCommit）の中の書き込みは、`App\Persistence\DirectWriteGuard`（SQL 実行後の検出。常に `LogicException`）が見る
- 他 shard の trx を `selectXxxForUpdate` すると、BEGIN の対象外なので `assertInTransactionForLock()` が `LogicException` にする。行ロックは、system か自分の shard に対して使う

### 行ロックの使い分け

行ロック（`SELECT ... FOR UPDATE`）は、その行を**誰が書きうるか**で決める。

- **本人しか書かない行は、行ロックを使わない。** `player.lock` に任せる。二重に取ってもデッドロックと待ちの原因になるだけ。
- **他人・共用・外部（他プレイヤーの API、ツール［返金など］、課金 Webhook、バッチ）が書きうる行は、その行を書く全ての経路で、本人の API も含めて、トランザクション内で `SELECT ... FOR UPDATE` して読み直してから更新する。** ロックの外で読んだ値で更新しない。理由: 行ロックは書く側が全員取らないと効かない。本人の API がロックなしで「読む → 絶対値で UPDATE」すると、他人の API の更新を上書きする（`player.lock` は同じプレイヤーの中だけの直列化で、他人の API とは直列にならない）。
- **自分と他人の両方を触る API は、他者が書きうる行を全経路でロックし、本人しか書かない行はロックしない。**

判断表（テーブルごとに誰が書くか）。「確認済み」は、コードで書き込み経路を全て追った範囲。それ以外は例で、実装時にその行の書き込み経路を確かめる。

| テーブル | 書く人 | 行ロック | 確認 |
|---|---|---|---|
| `trx_item` | 本人の API と、Wallet 移行バッチ（`api/app/Console/Commands/Wallet/MigrateItemsCommand` → `WalletItemMigrator::moveRow`。`trx_item` を `lockForUpdate` で読んで DELETE し、`trx_wallet` にも書く） | 本人の API は、`ItemService` から `WalletItemMigrator::migrate()` を `player.lock` の内側で呼び、lazy 移行（`wallet.lazy_migration`、既定 true）で移行行を `moveRow` でロック済み。競合しうるのは、コマンドを `player.lock` の外で通常運用中に流した場合だけ。コマンドはメンテナンス中に実行する前提（docblock）。`wallet.lazy_migration` を切ってコマンドだけで移す運用なら、バッチ稼働中は API を止める | 確認済み |
| `trx_player` | 本人の API | なし | API 経路のみ確認。`sign_up`・データ引き継ぎ・`AssignPlayersCommand` など、認証なし・管理系の経路は未確認 |
| `trx_vip_login_bonus` | 本人の API | なし | grep で API 以外の経路が無いことまで確認 |
| `trx_gacha`（日次・累計の回数、ステップ） | 本人の API（draw と login。どちらも `player.lock` の内側） | なし | grep で API 以外の書き込みが無いことを確認（運営ツールは `log_change_trx_gacha` を読むだけ）。draw の日次の上限は、同じプレイヤーの直列化（`player.lock`）で守る |
| `sys_player.vip_point` | 課金（`in_app_purchase/buy`）。本人の API が `player.lock` の内側で書く | なし。`login_bonus/receive`・`login_bonus/list`・login は読むだけで書かない。課金と receive は同じ `player.lock` で直列になり、課金が先ならレベルが上がった状態で判定する | API 経路のみ確認（課金以外の書き込みは `SysPlayerRepository` に見つからない）。ツール・バッチの経路は未確認 |
| `trx_mailbox` | 本人の API（receive など）と、`mailbox:delete-expired` バッチ（`is_delete` を `setModel()` で更新） | `OperationCollector` が `getDirty()` だけを書くので、バッチが書くのは `is_delete` と `updated_at` で、`is_received` は書き戻さない。本人の API は、`lock` に加えて `open`・`receive`・`receive_all`（ID 指定）も `FOR UPDATE` で読む（メールボックスの設計 `docs/design/mailbox/`。ID 指定の複数行は ID 昇順）。残る穴: バッチは毎日 03:00 に通常運用中に走り、行ロックなしで読むので、受け取りと同時なら `is_delete` が付く（実害は小さい。受け取り側は削除済みを検査して NOT_FOUND にする）。メールを他人が送る経路は API 内に見つからない（送信側は未実装）。実装するなら、sys に置くか設計変更として扱う（下の「他人が書く行は原則 sys」） | 確認済み（バッチと API） |
| `sys_guild`・`sys_guild_member`・`sys_guild_apply`（承認・脱退・メンバー数の上限） | 複数のプレイヤー（承認者・申請者・脱退者） | 承認のロック順は **申請行 → ギルド行 → 承認者のメンバー行 → ギルドのメンバー行（人数。昇順） → 申請者の `sys_player` 行 → 申請者の所属**。`sys_guild` の行が count → insert の mutex（`SysGuild` に人数列は無く、上限は `max_members`）。権限（役職）も人数・所属も FOR UPDATE の current read で、ロック後に再判定する。脱退も同じ向きで **本人の全申請行（昇順） → ギルド行 → 本人の `sys_player` 行 → 本人のメンバー行** を取る（ギルドIDだけは非ロックの読みで知る。本人の API は `player.lock` で直列なので所属はその間に変わらず、変わっていてもロック後の再判定で止める）。「プレイヤー行を最初に」取ると承認（ギルド行 → プレイヤー行）と逆順でデッドロックするので、脱退でも最初には取らない。最後の防波堤として `sys_guild_member.sys_player_id` は unique（一人一ギルド） | 確認済み（承認・脱退・作成）。未対応: 却下者の権限確認（`rejectApply`）は非ロックの読みのまま（メンバー数・所属に影響しない。降格済みの者が却下できる軽微な窓が残る） |
| `sys_chat_room`（グループの人数・`member_count`） | 複数のプレイヤー（招待・キック・退室） | `sys_chat_room` の行をミューテックスにして、人数の判定・メンバーの重複判定・`member_count` の書き直しを直列にする。判定の読み（`countByRoomIdForUpdate()` など）も FOR UPDATE の current read。`member_count` は数え直した値を絶対値で書く（全経路がロック下なので lost update にならず、ずれても次の操作で直る）。メッセージ送信・削除・部屋の作成は対象外 | 確認済み（招待・キック・退室・ロール変更）。ロール変更も部屋の行を最初に取り、実行者の権限確認をロック下の current read で行う。未対応: `leaveGroup` が部屋の type を見ない、OWNER の委譲処理が未実装（設計の判断が要る） |
| `sys_player_transfer_code`（引き継ぎコード） | 発行する本人の API（`account/transfer_code/issue`。`player.lock` の内側）と、新端末の引き継ぎ（`account/transfer_code/transfer`。認証前なので `player.lock` の外。成功で行を削除し、パスワードの間違いで失敗回数・ロックを更新する） | 書く 2 経路とも、トランザクション内で FOR UPDATE して読み直してから更新する。照合は `selectByTransferCodeForUpdate`（コードで読む）、発行は `selectByPlayerIdForUpdate`（プレイヤーIDで読む）。どちらも同じ 1 行を押さえるので直列になり、行を取る順序の逆転（デッドロック）は無い（発行は `player.lock` → この行だけ。引き継ぎはこの行 → 以降の書き込み）。ハッシュの計算は、ロックを持たないようにトランザクションの外で済ませる（発行は前、照合は前に読んで照合し、中で読み直したハッシュと同じときだけ結果を使う）。行が無いときはギャップロックで、「無い」の判定は直列にならないが、行が無いうちは引き継ぎ側が書く行も無いので害は無い | 確認済み（発行・引き継ぎ・削除。`IssueTransferCodeUseCase` / `TransferByCodeUseCase`） |
| フレンドの相手側の行 | 相手の API | 全経路でロック | 例 |
| `mst_*` の読み取り | 読み取り専用 | 不要 | 確認済み |

**行ロックの例外（一覧）**

判断表で行ロックを使う行は、次のどれかに当たるものだけ。ここに無い行で `FOR UPDATE` を使うときは、先にこの一覧へ足す（設計変更として扱う）。

| 分類 | 行 | 外から書く相手（根拠） |
|---|---|---|
| E1 バッチ・外部が書く | `trx_mailbox` | `mailbox:delete-expired` バッチが `is_delete` を書く（`api/app/Console/Commands/Mailbox/DeleteExpiredCommand.php`）。本人の `open`・`receive`・`receive_all`・`lock` が読み直す |
| E1 バッチ・外部が書く | `trx_item` | Wallet 移行バッチ（`WalletItemMigrator`。`lockForUpdate` で読んで移す）。本人の API からも lazy 移行で呼ぶ |
| E2 他のプレイヤーが書く | `sys_guild`・`sys_guild_member`・`sys_guild_apply` | 承認者・申請者・脱退者（ギルドの節を参照） |
| E2 他のプレイヤーが書く | `sys_player`（ギルド加入の相手の行） | 承認者が申請者の所属を確かめるとき（`GuildMemberRepositoryAdapter`。他人がこの人を操作するときの mutex） |
| E2 他のプレイヤーが書く | `sys_chat_room`・チャットのメンバー | 招待・キック・退室・ロール変更（チャットの節を参照） |
| E2 他のプレイヤーが書く | フレンドの相手側の行 | 相手の API（判断表の「フレンドの相手側の行」） |
| E3 認証前の経路が書く | `sys_player_transfer_code` | 新端末の引き継ぎ（`account/transfer_code/transfer`。認証前なので `player.lock` の外） |

上のどれにも当たらない行（例: `trx_gacha`・`trx_vip_login_bonus`・`trx_player`・`sys_player.vip_point`）は、本人の API だけが書くので、行ロックを使わず `player.lock` に任せる。判断表の「確認」欄で、書く経路を確かめたことを書く。

**`player.lock` の前提と限界**（これを根拠に「本人しか書かない」と言えるのは、次を満たすときだけ）

- 直列化の対象は `auth.token` 配下の POST だけ（認証後は全て POST なので参照系も含む）。GET（認証不要の公開エンドポイントだけ）と、`authenticated_player_id` の無いリクエスト（`sign_in`・`transfer`・認証なしの guild 参照など）は対象外。GET が trx に書くと守りが外れる（今は書き込みは全て POST にする方針）。
- 保持は30秒（`LOCK_SECONDS`）。処理が30秒を超えるとロックが先に切れる（冪等の `PROCESSING_TIMEOUT` は300秒）ので、30秒以内に終わる前提で書く。
- Redis が落ちたら 503 で通さない（穴ではない）。
- ミドルウェアの順序は `auth.token` → `idempotency` → `player.lock`（`api/routes/api.php`）。同じキーの同時リクエストは 409。

**例外と注意**

- MySQL の REPEATABLE READ では、ロックを待った後も普通の SELECT は古いスナップショットを読む。判定に使う読み（人数・状態）も `FOR UPDATE` の current read にする（`SysGuildMemberRepository::countByGuildIdForUpdate()`）。
- 所属行が無いときの `FOR UPDATE` はギャップロックで、複数のトランザクションが同時に取れる。「無いこと」の判定を直列化するには、相手のプレイヤー行（`sys_player`）など必ず存在する行を mutex にする（ギルドの承認・作成・脱退の二重所属確認）。
- 複数行をロックするときは主キーの昇順に取る（並びが揃わないとデッドロックする）。順序は `player.lock` → 他人の行を昇順。
- 共用の件数・残高は、行ロックより原子的な UPDATE（`SET n = n + 1`、条件つき UPDATE の影響行数で成否判定）で足りる場合がある。trx の「読む → メモリで計算 → 絶対値で UPDATE」の規約とは別の書き方なので、使うときは Repository のメソッドに閉じ込める。
- **他人が書く行は、原則 sys に置く**（`database.md` の「trx は本人だけが読み書きする」と揃える）。trx に他人が書く行を作るなら、設計変更として扱う。
- 他人のデータが別シャード（shard1〜3）にある場合、または trx と sys をまたぐ場合は、1つのトランザクションで両方をロックできない。まず別機能として設計する。この規約では決めない。
- Repository の行ロック読みは、基底の `selectForUpdate()`（Builder の作りは System / Trx の各基底に残してあり、System は固定の接続、Trx は `getConnection()` で決めた接続を使う）を使う。トランザクション外の検査は `_BaseRepository::assertInTransactionForLock()`、「キャッシュに同じ行があれば最新の値で差し替える」処理は `replaceCachedModelIfPresent()` に共通化してあり、外で呼ぶと `LogicException`（「トランザクションの中で呼ぶこと」）になる。**未統合**: `ChatRoomRepositoryAdapter`（229 行付近）と `ChatRoomMemberRepositoryAdapter`（144 行付近）は private の `assertInTransaction()` で同じ趣旨の検査を持ち、例外メッセージが System / Trx（「トランザクションの中で呼ぶこと」）とずれている。
- 行ロックは Repository のメソッドに閉じ込める（例: `selectByIdForUpdate()`）。`lockForUpdate()` を UseCase / Service / Controller に書かない。書き込みは従来どおり `setModel()` でキューに積む。trx の行をロックするメソッドは、`setConnection()` で接続を固定する。`_BaseRepository` が `connection` と `connectionExplicitlySet` を設定し、明示すると自動シャード解決を止める。バッチ向けには `forgetCachedModels()` とセットで使う（`api/app/Console/Commands/Mailbox/DeleteExpiredCommand.php` が参考）。
- 既存の `WalletItemMigrator`（`api/app/Domain/Item/Support/`）は、Domain 層で `lockForUpdate()` を呼び、`moveRow` が `DB::connection($connection)` も直書きしている（「Repository に閉じ込める」の例外）。バッチはメンテナンス中に流す運用に頼っている実例で、通常運用で流すなら上の `trx_item` の行を見直す。

## 8. ApiSession

`api/app/Persistence/ApiSession.php`。リクエストで確定したコンテキストを持つ scoped なクラスで、`NexusSecurity\Contracts\PlayerSessionInterface` と `Nexus\Core\UnitOfWork\Contracts\PlayerSessionResolverInterface` の実装としてもバインドされている。

- static メソッド: `getSysPlayerId()` / `hasSysPlayerId()`（未設定で get すると `RuntimeException`）、`getNow()`（プレイヤーID設定時に `ClockUtility::now()` で固定した `CarbonImmutable`）、`getLanguage()`、`resolveConnectionName()`（`shard{node_no}`）、`clearForTest()`
- 値を入れるのは Middleware（`VerifyAccessToken` がプレイヤーIDと時刻、`ResolveLanguage` が Accept-Language から言語）
- Controller は `ApiSession` をコンストラクタで受け取り、`execute()` のコールバック内で `getSysPlayerId()` を読んで UseCase に渡す
- Trx Repository はプレイヤーIDと接続先を ApiSession から自分で解決する（`App\Repositories\Shard\_BaseTrxRepository::resolveShardConnection()`）。Service のメソッドにプレイヤーIDを持ち回らなくても Repository は動く
- `resolveConnectionName()` は sys_sharding_node_player → sys_sharding_node を引き、Redis `shard:player:{id}` に1時間キャッシュする。TiDBモードでは常に `shard1`。プレイヤーが居ない文脈（コンソール等）では Trx Repository は既定接続を使う。シャーディングの詳細は [database.md](./database.md)

## 9. 例外とエラーコード

### 例外クラス

`api/app/Exceptions/`:

- `GameException(int $errorCode, string $message)` … 業務エラー。サブクラス `MasterDataException` / `TransactionDataException` / `SystemDataException` / `BusinessLogicException` は用途別の名前付きコンストラクタ（`::item()` など）を持つ
- `GameErrorCode` … アプリ層の5桁コード。インフラ層・パッケージ層のコードは別名だけを置く（例: `STAMINA_NOT_ENOUGH = StaminaErrorCode::INSUFFICIENT_STAMINA`）
- `InfraErrorCode` … 3桁以下のインフラ系コード

### エラーコード体系

| 範囲 | 定義場所 |
|---|---|
| 1-999 | `App\Exceptions\InfraErrorCode`（DB 100番台、Redis 200番台、暗号 300番台、データ整合性 400番台…、不明 999） |
| 1000-9999 | 各パッケージの `*ErrorCode`（現在あるのは `WalletErrorCode` 1000番台、`StaminaErrorCode` 1100番台、`ResourceErrorCode` 1900番台） |
| 10000-99999 | `App\Exceptions\GameErrorCode`。コンテキストごとに1000単位（Auth 10000、Player 11000、Unit 12000 … RewardTrack 22000、Mission 23000、汎用 99000）。割り当ては同クラスの冒頭コメント |

### レスポンスへの変換

変換の規則は `App\Exceptions\ApiExceptionRenderer` の1か所にだけ書く。`_BaseController::execute()`（`handleException()`）と `bootstrap/app.php` の `withExceptions`（`GameException` だけ。`execute()` の外で投げられた分）の両方がこれを呼ぶ。変換を変えるときはこのクラスだけを直す。それ以外の例外（バリデーション・認証・404 等）が `execute()` の外で出たときは Laravel 標準の描画になる。

- `GameException` → HTTP **299** + `{"error_code": int, "message": string}`（`Nexus\Core\ValueObjects\ErrorResponse::businessError()`）。`execute()` の中も外も同じ形で返す
- それ以外の例外 → システムエラー。`getCode()` が100-599ならそれをHTTPステータスに、それ以外は500。`error_code` は `getCode()`（0なら `InfraErrorCode::UNKNOWN_ERROR`）
- 本番（`app.env=production`）ではメッセージを固定文言に置き換える（`maskForProduction()`）
- どちらもログ（`trace` 付き）に残し Slack に通知する（除外コードは `AppServiceProvider::boot()` の `security.slack_ignore_error_codes`）
- ログの `trace` に関数の引数の値を出さない設定 `zend.exception_ignore_args` は、**本番だけ On、開発・テストは Off**（PHP 本体の既定。デバッグ時に引数が見えるようにするため）。Off だと引数（文字列は 15 文字まで。トークンの先頭・メール・通知本文の一部など）がログに出る。設定は `docker/api-php/zz-production.ini` と `docker/tool-php/zz-production.ini`。各 Dockerfile が、ビルド引数 `APP_ENV`（`docker-compose.yml` が `.env` の `APP_ENV` から渡す）が `production` のときだけ conf.d に置く。api（api-php・api-queue・api-reverb）と tool の両方が対象。変えたらイメージの再ビルドが要る（`./command/deploy.sh` は `up -d --build` で再ビルドする）。On にするのは `APP_ENV` が `production` のときだけ。staging・review・local・testing は Off のまま（実ユーザーに近いデータを置くようになったら見直す）。ビルド引数の `APP_ENV` は、シェルに `export` してあればそれが優先され、無ければ `.env` の値になる（`.env` の `APP_ENV` が `production` の環境でビルドしないと On にならない）。確かめ方: `docker compose exec -T api-php php -r 'var_dump(ini_get("zend.exception_ignore_args"));'`（本番相当は `string(1) "1"`、開発は `string(1) "0"`）。`api-queue`・`tool-php` も同じ形で確かめる（`docker compose exec -T api-queue php -r ...`、`docker compose exec -T tool-php php -r ...`）
- 例外: `ClientImplementationError`（目印のインターフェース）を実装した `GameException`（例: 購入の body の platform と X-Platform の不一致 `PlatformMismatchException`）は、クライアントの実装の誤りなので Slack に通知せず、本番でもメッセージをマスクしない（ログには残す）。HTTP 299 と `error_code` は同じ

### パッケージ例外の変換

パッケージは種類だけを持つ例外（例: `NexusGuild\Exceptions\GuildException::CODE_GUILD_FULL`）を投げ、api 側の `app/Domain/{Context}/Support/{Context}ExceptionTranslator` が `GameException` に変換する。同じ種類でも操作で返すコードが変わるため、操作ごとに入口を分けている。

```php
// app/Domain/Guild/UseCases/ApplySendUseCase.php
return GuildExceptionTranslator::forApplySend(function () use ($sysPlayerId, $guildId) {
    // nexus-guild の Service 呼び出し
});
```

現在の Translator: Guild, Friend, Chat, RewardTrack, Mission, Trade。

## タイムアウト（DB・Redis が応答しなくなったとき）

「落ちる」障害は例外ですぐ分かるが、「応答しなくなる」障害は、待つ上限が無いと php-fpm の worker が塞がり、全 API が詰まる。次の 3 層で待ちに上限を付ける。

| 層 | 設定 | 既定 |
| --- | --- | --- |
| MySQL の接続 | `DB_CONNECT_TIMEOUT`（`PDO::ATTR_TIMEOUT`。`config/database.php` の全 MySQL 接続） | 5 秒 |
| Redis の接続・応答 | `REDIS_TIMEOUT`・`REDIS_READ_TIMEOUT`（`default`・`cache` の両接続） | 2 秒・3 秒 |
| 1 リクエスト | `PHP_FPM_REQUEST_TERMINATE_TIMEOUT`（php-fpm の `request_terminate_timeout`。本番イメージのみ） | 30 秒 |

- Redis の応答待ちの上限は、キューが `block_for` を使わない（ブロッキング操作が無い）ことが前提。ブロッキングの読み（`BLPOP`・購読）を足すときは、その接続の `read_timeout` を、ブロックする秒数より長くするか 0 にすること
- Redis が使えないときの縮退（sys の版の DB 直読み、マスターの全件キャッシュ）は、この上限に達した例外でも働く。縮退までの時間は、最悪で `REDIS_TIMEOUT`（接続）か `REDIS_READ_TIMEOUT`（応答）＋リトライのバックオフ
- MySQL の読み取り・ロック待ちの上限は、ここでは入れていない（`innodb_lock_wait_timeout` は MySQL の既定のまま）。長いクエリや行ロックの待ちを切るかは、実際の負荷を見てから決める
- tool（運営ツール）の接続には入れていない。マスターの import など、長い処理があるため

## 10. アーキテクチャテスト

`api/tests/Architecture/`。規約の多くはここで強制している。落ちたらメッセージに直し方が書いてある。

| テスト | 強制していること |
|---|---|
| `ModuleBoundaryTest` | コンテキスト間は `Contracts\` 経由のみ、Domain→Http 禁止、ドメインパッケージから Eloquent/Facade/Http 禁止（4節） |
| `PackageIndependenceTest` | `packages/*/src` から `App\` を参照しない |
| `PackageRegistrationTest` | `packages/*` が api の `composer.json`（path リポジトリと require）・`phpstan.neon`・`phpunit.xml`（カバレッジ）の全てに登録されている |
| `ConverterLocationTest` | `*RepositoryAdapter` に変換メソッドを書かない。`app/Adapters` 配下は `toDto()` を持つ |
| `ServiceLayerTest` | Service での `save()` 直呼び禁止。Service / UseCase / Repository のクラス名サフィックス |
| `NoDirectEloquentWriteTest` | `app/` と `packages/` の本番コードで `$model->save()` / `delete()` / `forceDelete()` を呼ばない |
| `NoFullTableSelectOnSystemTest` | System Repository で全件取得しない。`_BaseSysRepository::selectAll()` は実行時に例外 |
| `RepositoryKeyDeclarationTest` | キーは Model の `$primaryKey` / `$selectKeys` に一本化し、Repository で再宣言しない |
| `RepositoryOneToOneModelTest` | `Repositories/{System,Master,Shard}/` の `*Repository` は同名の Model を持つ（テーブルと 1 対 1）。解消待ちの一覧に無い違反は落とす |
| `DataTransferObjectNamingTest` | パッケージの DTO にサフィックス（`Dto`/`DTO`）を付けない。ディレクトリ名は `DataTransferObjects` |
| `ResponseKeyNamingTest` | Request/Response の `*_id` キーはテーブル接頭辞付き（`apply_id` は不可）。例外は許可リスト |
| `MigrationNameUniquenessTest` | 同じDB（sys / mst / trx+log）のマイグレーション名が重複しない |
| `Psr4ConsistencyTest` | `api/app` の名前空間とディレクトリの大小文字が一致する |
| `AgentDocsInSyncTest` | `.opencode` が `.claude` へのシンボリックリンクである |

静的解析は PHPStan level 8（`api/phpstan.neon`）。実行方法は [development.md](./development.md)。

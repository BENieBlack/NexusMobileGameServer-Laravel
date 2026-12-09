<?php

declare(strict_types=1);

namespace App\PHPStan\Rules;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * UseCase / Service / Support から、QueryManager を通らない直接書き込みをすることを禁止するルール（許可リスト方式）
 *
 * 直接書き込み（`DB::table()->insert()`、`DB::connection()->statement()`、Eloquent の `Model::insert()` /
 * `query()->update()` / `increment()` など）は、`executeWithTransaction()` の BEGIN の対象を絞る検査
 * （`QueryManager` の `detect` / `narrow`）に見えない。実行時の検査（DirectWriteGuard）は SQL 実行後で、
 * 本番は収集のみ。そこで書く側を静的に止める。設計: docs/design/write-transaction-shard-narrowing.md の 7.3。
 *
 * 対象（ファイルのパスで決める）:
 * - `app/Domain/<コンテキスト>/{UseCases,Services,Support}/`
 * - `packages/nexus-<名前>/src/{UseCases,Services}/`（packages の Support は基盤のコードなので対象外）
 * 対象外: `Repositories/`（`*RepositoryAdapter` などは接続を指定して直接読み書きしてよい）、`Console/`（phpstan.neon の excludePaths）、
 *   packages の基盤（`QueryManager` など）。
 *
 * 禁止する呼び出し:
 * - `DB::` の静的呼び出し（`table`・`connection`・`statement`・`insert`・`update`・`delete`・`unprepared`・`transaction` など。
 *   `DB::table()` と `DB::connection()` は読み取りでも禁止。読み取りは Repository へ）
 * - Eloquent の静的な書き込み（`Model::insert/insertOrIgnore/upsert/truncate/create/forceCreate/updateOrCreate/destroy` など）
 * - Eloquent / Query の Builder・Relation への `insert/update/delete/upsert/truncate/increment/decrement/create` など
 * - Connection への `statement/insert/update/delete/unprepared/transaction` など
 * - Model インスタンスへの `increment()` / `decrement()`
 *
 * 許可リスト: ALLOWED_CLASSES（クラスの完全修飾名 => 理由）。新しい直接書き込みを足すときは、この定数へ
 * 理由つきで足す（レビューで理由を見る）。足す前に、Repository 経由（setModel など）にできないかを検討すること。
 *
 * @implements Rule<Node\Expr\CallLike>
 */
class NoDirectDatabaseWriteInDomainRule implements Rule
{
    /**
     * 許可リスト（現状の直接書き込みを固定する）。クラスの完全修飾名 => 許可する理由
     *
     * 足し方: 新しい直接書き込みが本当に必要なら、クラス名と「なぜ Repository 経由にできないか・どの接続へ書くか」を足す。
     * 他の shard へ書くなら、UseCase に #[TransactionConnections] の宣言も要る（設計 4.2）。
     *
     * @var array<string, string>
     */
    public const ALLOWED_CLASSES = [
        'App\Domain\Sharding\Services\ShardAssignmentService' => 'system の sys_sharding_node(_player) への割り当て。sign_up で shard が決まる前に、採番と件数を原子的に更新する（system のみ。QueryManager の INSERT では採番済みの id が取れない）',
        'App\Domain\Sharding\Services\PlayerShardLocatorService' => '全 shard の所属をプレイヤー ID で引く読み取りだけ（select のみ。書き込みは無い）。接続を実行時に選ぶため Repository にできない',
        'App\Domain\Item\Support\WalletItemMigrator' => '自分の shard の trx_item / trx_wallet を移行する自前のトランザクション（DB::connection()->transaction）。対象の接続は呼び出し側が自分の shard を渡す',
    ];

    /**
     * DB ファサードで禁止するメソッド（読み取りの table・connection も含む）
     */
    private const DB_FACADE_METHODS = [
        'table', 'connection', 'statement', 'insert', 'update', 'delete', 'unprepared', 'affectingStatement',
        'transaction', 'beginTransaction', 'commit', 'rollBack', 'raw',
    ];

    /**
     * Eloquent Model の静的な書き込み
     */
    private const MODEL_STATIC_METHODS = [
        'insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'upsert', 'truncate', 'create', 'forceCreate',
        'updateOrCreate', 'updateOrInsert', 'destroy', 'increment', 'decrement',
    ];

    /**
     * Eloquent / Query の Builder・Relation への書き込み
     */
    private const BUILDER_METHODS = [
        'insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'upsert', 'update', 'updateOrInsert', 'updateOrCreate',
        'delete', 'forceDelete', 'truncate', 'increment', 'decrement', 'incrementEach', 'decrementEach',
        'create', 'createMany', 'forceCreate',
    ];

    /**
     * Connection への書き込み
     */
    private const CONNECTION_METHODS = [
        'statement', 'insert', 'update', 'delete', 'unprepared', 'affectingStatement', 'transaction', 'beginTransaction',
    ];

    /**
     * Model インスタンスへの書き込み（save/update/delete は _BaseModel の実行時拒否と別のルールが見る）
     */
    private const MODEL_INSTANCE_METHODS = ['increment', 'decrement', 'incrementQuietly', 'decrementQuietly'];

    /**
     * @param  array<string, string>  $allowedClasses  許可リスト（テストが差し替える。本番は ALLOWED_CLASSES）
     */
    public function __construct(
        private ReflectionProvider $reflectionProvider,
        private array $allowedClasses = self::ALLOWED_CLASSES,
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    /**
     * @param  Node\Expr\CallLike  $node
     * @return array<int, RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->isTargetFile($scope->getFile())) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && array_key_exists($classReflection->getName(), $this->allowedClasses)) {
            return [];
        }

        $call = $this->describe($node, $scope);
        if ($call === null) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf(
                'UseCase / Service / Support から直接書き込み（%s）をしないでください。'.PHP_EOL.
                'Repository 経由（setModel() など）にしてください。どうしても必要なら、'.PHP_EOL.
                'NoDirectDatabaseWriteInDomainRule::ALLOWED_CLASSES に理由つきで足してください（設計 7.3）。',
                $call
            ))
                ->identifier('domain.noDirectDatabaseWrite')
                ->build(),
        ];
    }

    /**
     * 禁止する呼び出しなら、メッセージに載せる呼び出しの形（例: `DB::table()`）を返す
     */
    private function describe(Node\Expr\CallLike $node, Scope $scope): ?string
    {
        if ($node instanceof Node\Expr\StaticCall) {
            if (! $node->class instanceof Node\Name || ! $node->name instanceof Node\Identifier) {
                return null;
            }

            $method = $node->name->toString();
            $class = $scope->resolveName($node->class);

            if ($class === DB::class || $class === 'DB') {
                return in_array($method, self::DB_FACADE_METHODS, true) ? 'DB::'.$method.'()' : null;
            }

            if (in_array($method, self::MODEL_STATIC_METHODS, true) && $this->isModelClass($class)) {
                return $class.'::'.$method.'()';
            }

            return null;
        }

        if ($node instanceof Node\Expr\MethodCall) {
            if (! $node->name instanceof Node\Identifier) {
                return null;
            }

            $method = $node->name->toString();
            $type = $scope->getType($node->var);

            foreach ([
                [QueryBuilder::class, self::BUILDER_METHODS],
                [EloquentBuilder::class, self::BUILDER_METHODS],
                [Relation::class, self::BUILDER_METHODS],
                [Connection::class, self::CONNECTION_METHODS],
                [Model::class, self::MODEL_INSTANCE_METHODS],
            ] as [$class, $methods]) {
                if (in_array($method, $methods, true) && (new ObjectType($class))->isSuperTypeOf($type)->yes()) {
                    return '->'.$method.'()';
                }
            }
        }

        return null;
    }

    /**
     * Eloquent Model のクラスか（クラスを読み込まず、PHPStan のリフレクションで調べる）
     */
    private function isModelClass(string $class): bool
    {
        if (! $this->reflectionProvider->hasClass($class)) {
            return false;
        }

        $reflection = $this->reflectionProvider->getClass($class);

        return $reflection->getName() === Model::class || $reflection->isSubclassOf(Model::class);
    }

    /**
     * 対象のファイルか（UseCases / Services / Support のパスで決める）
     */
    private function isTargetFile(string $filePath): bool
    {
        $path = str_replace('\\', '/', $filePath);

        // app/Domain/<コンテキスト>/{UseCases,Services,Support}/
        if (preg_match('#/Domain/[^/]+/(UseCases|Services|Support)/#', $path) === 1) {
            return true;
        }

        // packages/nexus-<名前>/src/{UseCases,Services}/（基盤の Support は対象外）
        return preg_match('#/packages/nexus-[^/]+/src/(?:.+/)?(UseCases|Services)/#', $path) === 1;
    }
}

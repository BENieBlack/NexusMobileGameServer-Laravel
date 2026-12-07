<?php

declare(strict_types=1);

namespace App\Debug\LatencyTrace;

use Closure;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Redis\RedisManager;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Str;
use Nexus\Core\Tracing\SpanProbe;
use Throwable;

/**
 * 1 リクエストの処理の流れ（SQL・Redis・Cache・区間・トランザクション）を記録する。
 *
 * 記録するのは X-Latency-Trace: 1 のリクエストだけ（begin() で初めてリスナーを付ける）。
 * 読まないもの: SQL のバインド値（QueryExecuted::$bindings）・Redis の値（CommandExecuted::$parameters のうちキー以外）・
 * ヘッダー値・本文。JSON のスキーマは README（schema 1。区間のハンドラが入っているときは schema 2）。
 */
final class TraceRecorder
{
    public const SCHEMA = 1;

    /** 区間（spans）を持つ schema。SpanProbe のハンドラを差したリクエストだけ */
    public const SCHEMA_SPANS = 2;

    public const REQUEST_HEADER = 'X-Latency-Trace';

    public const RESPONSE_HEADER = 'X-Latency-Trace-Id';

    /** キー（parameters[0]）を持つ Redis コマンド。ここに無いコマンドは command 名だけをラベルにする */
    private const KEY_COMMANDS = [
        'get', 'set', 'setex', 'psetex', 'setnx', 'getset', 'getdel', 'exists', 'del', 'unlink',
        'incr', 'incrby', 'incrbyfloat', 'decr', 'decrby', 'expire', 'pexpire', 'expireat',
        'ttl', 'pttl', 'persist', 'type', 'append', 'mget',
    ];

    /** calls・tx・未吸収の Redis コマンドの件数の上限。超えたら truncated にして以降は記録しない（メモリを抑える） */
    public const MAX_ENTRIES = 5000;

    /** Cache イベントが同じキーの Redis コマンドを探すとき、末尾から遡る最大の件数（O(n²) にしない） */
    private const PENDING_SCAN_WINDOW = 200;

    private const NON_CONNECTION_CONFIG_KEYS = ['client', 'options', 'clusters'];

    private bool $active = false;

    private bool $attached = false;

    private bool $overflowed = false;

    private int $runSequence = 0;

    private string $traceId = '';

    private float $origin = 0.0;

    private ?float $bootedAt = null;

    private ?float $routeMatchedAt = null;

    private ?float $handledAt = null;

    /** 区間の記録。ハンドラを差したリクエストだけ持つ（null なら schema 1） */
    private ?SpanRecorder $spans = null;

    /** @var array<int, array<string, mixed>> */
    private array $calls = [];

    /**
     * calls と同じ添字。Redis コマンドの（prefix 付きの）キーと、Cache イベントに吸収済みかどうか。
     *
     * @var array<int, array{keys: list<string>, claimed: bool}>
     */
    private array $pendingRedis = [];

    /** @var list<array{event: string, at_ms: float}> */
    private array $tx = [];

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(): int */
    private readonly Closure $hrtime;

    /**
     * @param  (Closure(): float)|null  $clock  現在時刻（秒、microtime(true) 相当）。テストで差し替える
     * @param  (Closure(): int)|null  $hrtime  hrtime(true) 相当（ns）。区間の計測。テストで差し替える
     */
    public function __construct(
        private readonly Application $app,
        private readonly KeyNormalizer $keys,
        private readonly SqlNormalizer $sql,
        private readonly CallerResolver $callers,
        private readonly TraceStore $store,
        ?Closure $clock = null,
        ?Closure $hrtime = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->hrtime = $hrtime ?? static fn (): int => hrtime(true);
    }

    public function shouldRecord(Request $request): bool
    {
        return $request->headers->get(self::REQUEST_HEADER) === '1';
    }

    /**
     * 起点: LARAVEL_START（public/index.php が define）。PHPUnit・artisan では未定義なので REQUEST_TIME_FLOAT、それも無ければ記録の開始時刻。
     */
    public static function resolveOrigin(?float $laravelStart, ?float $requestTimeFloat, float $now): float
    {
        return $laravelStart ?? $requestTimeFloat ?? $now;
    }

    /** `$app->booted()` から呼ぶ。「boot まで」の終わり */
    public function markBooted(): void
    {
        $this->bootedAt = ($this->clock)();
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function traceId(): string
    {
        return $this->traceId;
    }

    /**
     * リクエストの記録を始める（ヘッダーがあるときだけ呼ばれる）。リスナーは 1 つのアプリにつき 1 回だけ付け、active で ON/OFF する。
     */
    public function begin(): void
    {
        // 記録の失敗でリクエストを壊さない（失敗したら記録を止める）
        try {
            $this->start();
        } catch (Throwable) {
            $this->active = false;
            $this->spans = null;
            SpanProbe::reset();
        }
    }

    private function start(): void
    {
        // 区間の時計の対（microtime と hrtime）は連続して取る。間に別の処理（uuid 生成・activate など）を挟むと、
        // その時間ぶん区間の時刻が calls（microtime 起点）より早くずれる（設計 4.5.2）
        $now = ($this->clock)();
        $beginHrtime = ($this->hrtime)();
        $laravelStart = defined('LARAVEL_START') ? (float) constant('LARAVEL_START') : null;
        $requestTime = isset($_SERVER['REQUEST_TIME_FLOAT']) && is_float($_SERVER['REQUEST_TIME_FLOAT']) ? $_SERVER['REQUEST_TIME_FLOAT'] : null;

        $origin = self::resolveOrigin($laravelStart, $requestTime, $now);
        $this->activate($origin);
        $this->enableSpans(($now - $origin) * 1000, $beginHrtime);
        $this->bootedAt = BootClock::bootedAt();

        $this->attachListeners();
        $this->attachRedisDispatcher();

        $sequence = $this->runSequence;
        $this->app->terminating(fn () => $this->safely(fn () => $this->finish($sequence)));
    }

    /**
     * 状態を初期化して記録を ON にする（リスナーは付けない。テストはここからイベントを直接渡せる）。
     */
    public function activate(float $origin): void
    {
        $this->runSequence++;
        $this->active = true;
        $this->traceId = (string) Str::uuid();
        $this->origin = $origin;
        $this->routeMatchedAt = null;
        $this->handledAt = null;
        $this->calls = [];
        $this->pendingRedis = [];
        $this->tx = [];
        $this->overflowed = false;
        $this->spans = null;
    }

    /**
     * 区間の記録を始め、SpanProbe にハンドラを差す（activate の後。ヘッダー有りのリクエストだけ）。
     * これを呼ぶと保存する JSON は schema 2 になる。
     *
     * @param  float  $beginOffsetMs  microtime の起点からの ms（丸め前）
     * @param  int|null  $beginHrtime  $beginOffsetMs の microtime と対で取った hrtime（ns）。null なら、いま取る（テスト用）
     */
    public function enableSpans(float $beginOffsetMs, ?int $beginHrtime = null): void
    {
        $spans = new SpanRecorder(new SpanLabelNormalizer, $beginOffsetMs, $beginHrtime ?? ($this->hrtime)(), $this->hrtime);
        $this->spans = $spans;

        SpanProbe::setHandler(fn (string $kind, string $label): ?Closure => $this->active && $this->spans === $spans ? $spans->enter($kind, $label) : null);
    }

    public function recordQuery(QueryExecuted $event): void
    {
        if (! $this->active) {
            return;
        }

        // end 時刻は debug_backtrace より前に取る（backtrace の時間を直前のすきまに入れない。設計 4.5.2）
        $endMs = $this->nowMs();
        $caller = $this->callers->capture();
        $this->addCall('sql', (float) $event->time, $event->connectionName, $this->sql->normalize($event->sql), $caller, null, $endMs);
    }

    public function recordRedisCommand(CommandExecuted $event): void
    {
        if (! $this->active) {
            return;
        }

        $endMs = $this->nowMs(); // backtrace・キー正規化より前に取る
        $command = strtolower($event->command);
        $keys = $this->extractKeys($command, $event->parameters);

        $label = strtoupper($command);

        if ($keys !== [] && in_array($command, self::KEY_COMMANDS, true)) {
            $label .= ' '.$this->keys->normalize($this->keys->stripCachePrefix($keys[0], $this->cachePrefix()));
        }

        $index = $this->addCall('redis', (float) $event->time, $event->connectionName, $label, $this->callers->capture(), null, $endMs);
        if ($index !== null) {
            $this->pendingRedis[$index] = ['keys' => $keys, 'claimed' => false];
        }
    }

    public function recordCacheHit(CacheHit $event): void
    {
        $this->recordCache($event->key, 'hit');
    }

    public function recordCacheMissed(CacheMissed $event): void
    {
        $this->recordCache($event->key, 'miss');
    }

    public function recordKeyWritten(KeyWritten $event): void
    {
        $this->recordCache($event->key, null);
    }

    public function recordTransaction(string $event): void
    {
        if (! $this->active) {
            return;
        }

        if (count($this->tx) >= self::MAX_ENTRIES) {
            $this->overflowed = true;

            return;
        }

        $this->tx[] = ['event' => $event, 'at_ms' => $this->nowMs()];
    }

    public function recordRouteMatched(): void
    {
        if ($this->active && $this->routeMatchedAt === null) {
            $this->routeMatchedAt = ($this->clock)();
        }
    }

    public function recordRequestHandled(RequestHandled $event): void
    {
        if (! $this->active) {
            return;
        }

        $this->handledAt = ($this->clock)();
        // RequestHandled で付ける（terminating ではレスポンスの送信に間に合わない）
        $event->response->headers->set(self::RESPONSE_HEADER, $this->traceId);
    }

    /**
     * terminating の最後: 記録を止めてから保存する（保存の Redis コマンドは記録しない）。
     */
    public function finish(int $sequence): void
    {
        if (! $this->active || $sequence !== $this->runSequence) {
            return;
        }

        $terminatedAt = ($this->clock)();
        $this->active = false;
        // 閉じていない区間（exit・致命的エラー）をここで閉じ、ハンドラを外す（次のリクエストに残さない）
        $this->spans?->finish();
        SpanProbe::reset();

        try {
            $this->store->put($this->traceId, $this->toArray($terminatedAt, memory_get_peak_usage(true)));
        } catch (Throwable) {
            // 記録の失敗でリクエストを壊さない
        }
    }

    /**
     * 保存する JSON の中身（スキーマ 1。区間のハンドラが入っていたときは 2。README）。
     *
     * @return array<string, mixed>
     */
    public function toArray(float $terminatedAt, int $memoryPeakBytes): array
    {
        $marks = $this->resolveMarks($terminatedAt);

        $calls = $this->calls;
        $order = array_keys($calls);
        usort($order, static fn (int $a, int $b): int => [$calls[$a]['start_ms'], $a] <=> [$calls[$b]['start_ms'], $b]);

        $trace = [
            'schema' => $this->spans !== null ? self::SCHEMA_SPANS : self::SCHEMA,
            'total_ms' => $marks['handled'],
            'total_with_terminate_ms' => $marks['terminated'],
            'memory_peak_bytes' => $memoryPeakBytes,
            'truncated' => $this->overflowed || ($this->spans?->hadUnclosed() ?? false),
            'sections' => [
                ['kind' => 'boot', 'start_ms' => 0.0, 'end_ms' => $marks['booted']],
                ['kind' => 'routing', 'start_ms' => $marks['booted'], 'end_ms' => $marks['routed']],
                ['kind' => 'response', 'start_ms' => $marks['routed'], 'end_ms' => $marks['handled']],
                ['kind' => 'terminate', 'start_ms' => $marks['handled'], 'end_ms' => $marks['terminated']],
            ],
            'calls' => array_map(static fn (int $i): array => $calls[$i], $order),
            'tx' => $this->tx,
        ];

        if ($this->spans !== null) {
            // キーを足すだけ（schema 1 のキーは変えない）。spans は id 昇順＝開始順
            $trace['spans_truncated'] = $this->spans->overflowed();
            $trace['spans'] = $this->spans->toArray();
        }

        return $trace;
    }

    /**
     * 区間の境目を ms にする。欠けた印（ルートが無い 404 など）は次の印に寄せ、逆戻りしないようにそろえる。
     *
     * @return array{booted: float, routed: float, handled: float, terminated: float}
     */
    private function resolveMarks(float $terminatedAt): array
    {
        $terminated = $this->toMs($terminatedAt);
        $handled = $this->handledAt !== null ? $this->toMs($this->handledAt) : $terminated;
        $routed = $this->routeMatchedAt !== null ? $this->toMs($this->routeMatchedAt) : $handled;
        $booted = $this->bootedAt !== null ? $this->toMs($this->bootedAt) : 0.0;

        $handled = min($handled, $terminated);
        $routed = min($routed, $handled);
        $booted = max(0.0, min($booted, $routed));

        return ['booted' => $booted, 'routed' => $routed, 'handled' => $handled, 'terminated' => $terminated];
    }

    private function recordCache(string $key, ?string $result): void
    {
        if (! $this->active) {
            return;
        }

        $endMs = $this->nowMs(); // backtrace・キー正規化より前に取る
        $prefix = $this->cachePrefix();
        $fullKey = $prefix.$key;
        $label = $this->keys->normalize($key);
        $kind = str_starts_with($label, 'mst:') ? 'master_cache' : 'redis';

        $match = $this->findPendingRedis($fullKey);

        if ($match === null) {
            // 対応する Redis コマンドが無い（array ストアなど）。時間は不明なので 0
            $this->addCall($kind, 0.0, null, $label, $this->callers->capture(), $result, $endMs);

            return;
        }

        [$index, $alreadyClaimed] = $match;

        if ($alreadyClaimed) {
            // mget のように 1 コマンドが複数のキーを持つ。時間は最初のイベントだけに持たせ、二重に数えない
            $added = $this->addCall($kind, 0.0, $this->stringOrNull($this->calls[$index]['connection'] ?? null), $label, $this->callers->capture(), $result, $endMs);

            if ($added !== null) {
                $this->calls[$added]['start_ms'] = $this->calls[$index]['start_ms'];
            }

            return;
        }

        // Redis コマンドの行を Cache の行に置き換える（画像の 1 行は Cache イベントが基準。時間は吸収したコマンドの time）
        $this->calls[$index]['kind'] = $kind;
        $this->calls[$index]['label'] = $label;
        $this->calls[$index]['result'] = $result;
        $this->pendingRedis[$index]['claimed'] = true;
    }

    /**
     * 同じキーを持つ、直近の Redis コマンドを探す。未吸収を優先し、無ければ複数キーのコマンドの吸収済み分。
     *
     * @return array{int, bool}|null [calls の添字, 吸収済みか]
     */
    private function findPendingRedis(string $fullKey): ?array
    {
        $claimedMulti = null;

        $steps = 0;

        for ($i = array_key_last($this->pendingRedis); $i !== null && $i >= 0 && $steps < self::PENDING_SCAN_WINDOW; $i--) {
            $steps++;
            $pending = $this->pendingRedis[$i] ?? null;

            if ($pending === null || ! in_array($fullKey, $pending['keys'], true)) {
                continue;
            }

            if (! $pending['claimed']) {
                return [$i, false];
            }

            if (count($pending['keys']) > 1 && $claimedMulti === null) {
                $claimedMulti = $i;
            }
        }

        return $claimedMulti !== null ? [$claimedMulti, true] : null;
    }

    /**
     * Redis コマンドのキー（prefix 付き）だけを取り出す。値（SET の引数など）は読まない。
     *
     * @param  array<mixed>  $parameters
     * @return list<string>
     */
    private function extractKeys(string $command, array $parameters): array
    {
        if (in_array($command, self::KEY_COMMANDS, true)) {
            $first = $parameters[0] ?? null;

            if (is_string($first)) {
                return [$first];
            }

            return is_array($first) ? array_values(array_filter($first, 'is_string')) : [];
        }

        // eval / evalsha（phpredis: [script, [keys..., args...], numKeys]）。キーの位置だけ読む
        if ($command === 'eval' || $command === 'evalsha') {
            $arguments = $parameters[1] ?? null;
            $numKeys = $parameters[2] ?? null;

            if (is_array($arguments) && is_int($numKeys)) {
                return array_values(array_filter(array_slice(array_values($arguments), 0, $numKeys), 'is_string'));
            }
        }

        return [];
    }

    /**
     * @param  array{caller: ?string, stack: list<string>}  $caller
     * @param  float|null  $endMs  呼び出しの end 時刻（起点からの ms）。呼び出し側が backtrace より前に取った値。null ならいま取る
     */
    private function addCall(string $kind, float $ms, ?string $connection, string $label, array $caller, ?string $result, ?float $endMs = null): ?int
    {
        if (count($this->calls) >= self::MAX_ENTRIES) {
            $this->overflowed = true;

            return null;
        }

        $index = count($this->calls);
        $this->calls[$index] = [
            'kind' => $kind,
            'start_ms' => round(max(0.0, ($endMs ?? $this->nowMs()) - $ms), 2),
            'ms' => round($ms, 2),
            'connection' => $connection,
            'label' => $label,
            'caller' => $caller['caller'],
            'stack' => $caller['stack'],
            'result' => $result,
        ];

        if ($this->spans !== null) {
            // その時点で開いていた最も内側の区間（無ければ null）
            $spanId = $this->spans->currentId();
            $this->calls[$index]['span'] = $spanId;
            $this->spans->markCall($spanId);
        }

        return $index;
    }

    private function nowMs(): float
    {
        return $this->toMs(($this->clock)());
    }

    private function toMs(float $time): float
    {
        return round(($time - $this->origin) * 1000, 2);
    }

    private function cachePrefix(): string
    {
        $prefix = $this->app->make('config')->get('cache.prefix');

        return is_string($prefix) ? $prefix : '';
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * 記録の失敗（バグ・想定外の値）を本体のリクエストに漏らさない。
     *
     * @param  Closure(): void  $callback
     */
    private function safely(Closure $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // 握りつぶす（ログにも値は出さない）
        }
    }

    private function attachListeners(): void
    {
        if ($this->attached) {
            return;
        }

        $this->attached = true;
        $events = $this->app->make('events');

        $events->listen(QueryExecuted::class, fn (QueryExecuted $e) => $this->safely(fn () => $this->recordQuery($e)));
        $events->listen(CommandExecuted::class, fn (CommandExecuted $e) => $this->safely(fn () => $this->recordRedisCommand($e)));
        $events->listen(CacheHit::class, fn (CacheHit $e) => $this->safely(fn () => $this->recordCacheHit($e)));
        $events->listen(CacheMissed::class, fn (CacheMissed $e) => $this->safely(fn () => $this->recordCacheMissed($e)));
        $events->listen(KeyWritten::class, fn (KeyWritten $e) => $this->safely(fn () => $this->recordKeyWritten($e)));
        $events->listen(TransactionBeginning::class, fn () => $this->safely(fn () => $this->recordTransaction('begin')));
        $events->listen(TransactionCommitted::class, fn () => $this->safely(fn () => $this->recordTransaction('commit')));
        $events->listen(TransactionRolledBack::class, fn () => $this->safely(fn () => $this->recordTransaction('rollback')));
        $events->listen(RouteMatched::class, fn () => $this->safely(fn () => $this->recordRouteMatched()));
        $events->listen(RequestHandled::class, fn (RequestHandled $e) => $this->safely(fn () => $this->recordRequestHandled($e)));
    }

    /**
     * 既存・新規の Redis 接続にイベント dispatcher を渡す。
     * Redis::enableEvents() は接続が作られた時点でしか効かない（PHPUnit の setUp のように先に作られていると効かない）ので、
     * 作成済みの接続には Connection::setEventDispatcher を直接呼ぶ。
     */
    private function attachRedisDispatcher(): void
    {
        /** @var mixed $manager */
        $manager = $this->app->make('redis');

        if (! $manager instanceof RedisManager) {
            return;
        }

        // 新しく作られる接続用（作成済みの接続には効かないので、下で直接渡す）
        $manager->enableEvents();

        $config = $this->app->make('config')->get('database.redis', []);

        if (! is_array($config)) {
            return;
        }

        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        foreach (array_keys($config) as $name) {
            if (! is_string($name) || in_array($name, self::NON_CONNECTION_CONFIG_KEYS, true)) {
                continue;
            }

            try {
                /** @var mixed $connection */
                $connection = $manager->connection($name);

                if ($connection instanceof RedisConnection) {
                    $connection->setEventDispatcher($events);
                }
            } catch (Throwable) {
                // 繋がらない接続は記録の対象外にする（リクエストは壊さない）
            }
        }
    }
}

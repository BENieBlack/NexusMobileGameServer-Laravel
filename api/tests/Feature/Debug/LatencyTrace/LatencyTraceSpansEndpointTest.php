<?php

declare(strict_types=1);

namespace Tests\Feature\Debug\LatencyTrace;

use App\Debug\LatencyTrace\TraceRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Nexus\Core\Tracing\SpanProbe;
use PHPUnit\Framework\Attributes\Test;
use Tests\RefreshMultipleDatabases;
use Tests\TestCase;

/**
 * 実際の API を X-Latency-Trace: 1 で叩き、区間（schema 2）が保存・取得されること。
 */
class LatencyTraceSpansEndpointTest extends TestCase
{
    use RefreshMultipleDatabases;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        ['token' => $this->token] = $this->signUpPlayer();
    }

    protected function tearDown(): void
    {
        SpanProbe::reset();

        parent::tearDown();
    }

    #[Test]
    public function ヘッダー有りの_player_me_は_controller_と_usecase_の区間を含む_schema_2_を返す(): void
    {
        $trace = $this->trace('/api/player/me');

        $this->assertSame(2, $trace['schema']);
        $this->assertFalse($trace['spans_truncated']);
        $kinds = array_column($trace['spans'], 'kind');
        $this->assertContains('controller', $kinds);
        $this->assertContains('usecase', $kinds);

        $byKind = array_column($trace['spans'], null, 'kind');
        $this->assertSame('Http\\Controllers\\PlayerController::execute', $byKind['controller']['label']);
        $this->assertSame('Domain\\Player\\UseCases\\MeUseCase::handle', $byKind['usecase']['label']);
        $this->assertNull($byKind['controller']['parent']);
        $this->assertSame($byKind['controller']['id'], $byKind['usecase']['parent']);

        $this->assertSpansWellFormed($trace);
    }

    #[Test]
    public function ログインは_transaction_と_repository_の区間も持ち_calls_の_span_が区間に入る(): void
    {
        $trace = $this->trace('/api/auth/login');

        $kinds = array_unique(array_column($trace['spans'], 'kind'));
        $this->assertContains('transaction', $kinds);
        $this->assertContains('repository', $kinds);
        $this->assertSpansWellFormed($trace);

        $ids = array_column($trace['spans'], 'id');
        $withSpan = array_filter($trace['calls'], fn (array $c) => $c['span'] !== null);
        $this->assertNotEmpty($withSpan);
        foreach ($trace['calls'] as $call) {
            $this->assertArrayHasKey('span', $call);
            $this->assertTrue($call['span'] === null || in_array($call['span'], $ids, true));
        }

        // hrtime と microtime の一致: 呼び出しの [start, end] が属する区間の [start, end] に入る（±0.05 ms）
        $spans = array_column($trace['spans'], null, 'id');
        foreach ($withSpan as $call) {
            $span = $spans[$call['span']];
            $this->assertGreaterThanOrEqual($span['start_ms'] - 0.05, $call['start_ms'], $span['label']);
            $this->assertLessThanOrEqual($span['start_ms'] + $span['ms'] + 0.05, $call['start_ms'] + $call['ms'], $span['label']);
        }
    }

    #[Test]
    public function 区間は子の_ms_の合計が親の_ms_に収まる(): void
    {
        $trace = $this->trace('/api/auth/login');

        $childSum = [];
        foreach ($trace['spans'] as $span) {
            if ($span['parent'] !== null) {
                $childSum[$span['parent']] = ($childSum[$span['parent']] ?? 0.0) + $span['ms'];
            }
        }

        foreach ($trace['spans'] as $span) {
            $this->assertLessThanOrEqual($span['ms'] + 0.01 * (1 + count($trace['spans'])), $childSum[$span['id']] ?? 0.0);
        }
    }

    #[Test]
    public function 保存した_json_に絶対パス_値_file_caller_が出ない(): void
    {
        $response = $this->withHeaders($this->authHeaders($this->token) + ['X-Latency-Trace' => '1'])->postJson('/api/auth/login');
        $raw = (string) $this->postJson('/api/debug/latency-trace/get', ['trace_id' => (string) $response->headers->get('X-Latency-Trace-Id')])->getContent();

        $trace = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($trace);

        $this->assertStringNotContainsString(base_path(), $raw);
        $this->assertStringNotContainsString($this->token, $raw);

        foreach ($trace['spans'] as $span) {
            $this->assertSame(['id', 'parent', 'kind', 'label', 'start_ms', 'ms'], array_keys($span));
            $this->assertMatchesRegularExpression('/^[A-Za-z_][A-Za-z0-9_\\\\]*(::[A-Za-z_][A-Za-z0-9_]*)?…?$|^(\(anonymous\)|\{closure\}|…)$/u', $span['label']);
            $this->assertStringNotContainsString('/', $span['label']);
        }
    }

    #[Test]
    public function ヘッダー無しではハンドラが_null_のまま_保存もされない(): void
    {
        $response = $this->withHeaders($this->authHeaders($this->token))->postJson('/api/player/me');

        $response->assertOk();
        $this->assertNull($response->headers->get('X-Latency-Trace-Id'));
        $this->assertFalse(SpanProbe::isEnabled());
        $this->assertFalse($this->app->make(TraceRecorder::class)->isActive());
    }

    #[Test]
    public function ヘッダー有りのリクエストの後_ハンドラは_null_に戻る(): void
    {
        $this->withHeaders($this->authHeaders($this->token) + ['X-Latency-Trace' => '1'])->postJson('/api/player/me')->assertOk();

        $this->assertFalse(SpanProbe::isEnabled());
    }

    #[Test]
    public function ヘッダー無しのリクエストの先頭で前のハンドラが_null_に戻る(): void
    {
        $seen = null;
        Route::post('api/_span_probe_stale', function () use (&$seen) {
            $seen = SpanProbe::isEnabled();

            return response()->json(['ok' => true]);
        });

        // 前のリクエストの残りを模す
        SpanProbe::setHandler(fn (): ?\Closure => null);

        $this->postJson('api/_span_probe_stale')->assertOk();

        $this->assertFalse($seen);
    }

    #[Test]
    public function 区間の中で例外が出てもエラーレスポンスになり_区間は閉じて保存される(): void
    {
        Route::post('api/_span_probe_error', fn () => SpanProbe::run('App\\Domain\\Fake\\FakeService::boom', function () {
            DB::connection('system')->select('select 1 as a');

            throw new \RuntimeException('boom');
        }));

        $response = $this->withHeader('X-Latency-Trace', '1')->postJson('api/_span_probe_error');

        $response->assertStatus(500);
        $traceId = (string) $response->headers->get('X-Latency-Trace-Id');
        $trace = $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])->json();

        $this->assertSame(2, $trace['schema']);
        $this->assertSame('Domain\\Fake\\FakeService::boom', $trace['spans'][0]['label']);
        $this->assertGreaterThan(0, $trace['spans'][0]['ms']);
        $this->assertNotNull($trace['calls'][0]['span']);
    }

    /**
     * @return array<string, mixed>
     */
    private function trace(string $uri): array
    {
        $response = $this->withHeaders($this->authHeaders($this->token) + ['X-Latency-Trace' => '1'])->postJson($uri);
        $response->assertOk();

        $traceId = (string) $response->headers->get('X-Latency-Trace-Id');
        $this->assertNotSame('', $traceId);

        /** @var array<string, mixed> $trace */
        $trace = $this->postJson('/api/debug/latency-trace/get', ['trace_id' => $traceId])->json();

        return $trace;
    }

    /**
     * id 昇順・親が先にある・時間が非負。
     *
     * @param  array<string, mixed>  $trace
     */
    private function assertSpansWellFormed(array $trace): void
    {
        $seen = [];
        $last = 0;

        foreach ($trace['spans'] as $span) {
            $this->assertGreaterThan($last, $span['id']);
            $this->assertTrue($span['parent'] === null || isset($seen[$span['parent']]));
            $this->assertGreaterThanOrEqual(0, $span['ms']);
            $this->assertGreaterThanOrEqual(0, $span['start_ms']);
            $seen[$span['id']] = true;
            $last = $span['id'];
        }
    }
}

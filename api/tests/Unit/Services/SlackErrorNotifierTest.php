<?php

namespace Tests\Unit\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use NexusSecurity\Services\SlackErrorNotifier;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * SlackErrorNotifier のユニットテスト
 *
 * 送信は Http ファサード経由なので、Http::fake で実際の slack.com へは出さない。
 * 送信の分岐（成功・失敗・例外）と、送信に至らない分岐（設定が無効・無視するエラーコード）は notify() を通して固定し、
 * 送信内容の組み立て（buildPayload とマスク）は private メソッドを直接呼んで固定する。
 */
class SlackErrorNotifierTest extends TestCase
{
    /**
     * @param  array<int, mixed>  $args
     */
    private function callPrivate(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(SlackErrorNotifier::class, $method);

        return $ref->invoke(new SlackErrorNotifier, ...$args);
    }

    private function postRequest(): Request
    {
        return Request::create('/api/test?x=1', 'POST', [
            'name' => 'taro',
            'password' => 'pw-secret',
            'nested' => ['access_token' => 'tok-secret', 'keep' => 'ok'],
        ], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer abc-secret',
            'HTTP_X_CLIENT_SIGNATURE' => 'sig-secret',
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    // =========================================================
    // notify: 送信に至らない分岐
    // =========================================================

    #[Test]
    public function チャンネルが未設定なら何もせず戻る(): void
    {
        Http::fake();
        config(['security.slack_error_channel' => null, 'security.slack_bot_token' => 'xoxb-dummy']);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        Http::assertNothingSent();
    }

    #[Test]
    public function トークンが空なら何もせず戻る(): void
    {
        Http::fake();
        config(['security.slack_error_channel' => 'C123', 'security.slack_bot_token' => '']);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        Http::assertNothingSent();
    }

    #[Test]
    public function 無視するエラーコードなら送らずに戻る(): void
    {
        Http::fake();
        config([
            'security.slack_error_channel' => 'C123',
            'security.slack_bot_token' => 'xoxb-dummy',
            'security.slack_ignore_error_codes' => [10001, 10002],
        ]);

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10002);

        Http::assertNothingSent();
    }

    #[Test]
    public function is_ignoredは含まれるコードだけtrueを返す(): void
    {
        config(['security.slack_ignore_error_codes' => [10001]]);

        $this->assertTrue($this->callPrivate('isIgnored', [10001]));
        $this->assertFalse($this->callPrivate('isIgnored', [10003]));
    }

    // =========================================================
    // buildPayload
    // =========================================================

    #[Test]
    public function ペイロードにチャンネル・_ur_l・エラーコード・メッセージが入る(): void
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $this->postRequest(), 10001, 'C123']);

        $this->assertSame('C123', $payload['channel']);
        $this->assertStringContainsString('10001: boom', $payload['text']);
        $this->assertStringContainsString('/api/test?x=1', $payload['text']);
        $this->assertCount(4, $payload['blocks']);
        $this->assertStringContainsString('RuntimeException', $payload['blocks'][0]['text']['text']);
    }

    #[Test]
    public function 機密ヘッダと機密フィールドはマスクされる(): void
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $this->postRequest(), 10001, 'C123']);

        $headers = $payload['blocks'][2]['text']['text'];
        $body = $payload['blocks'][3]['text']['text'];

        $this->assertStringNotContainsString('abc-secret', $headers);
        $this->assertStringNotContainsString('sig-secret', $headers);
        $this->assertStringContainsString('***MASKED***', $headers);
        $this->assertStringContainsString('application/json', $headers);

        $this->assertStringNotContainsString('pw-secret', $body);
        $this->assertStringNotContainsString('tok-secret', $body);
        $this->assertStringContainsString('taro', $body);
        $this->assertStringContainsString('"keep": "ok"', $body);
    }

    #[Test]
    public function pos_t以外のリクエストはヘッダとボディを載せない(): void
    {
        $request = Request::create('/api/test', 'GET', ['password' => 'pw-secret']);

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $this->assertStringContainsString('(POST以外のリクエスト)', $payload['blocks'][2]['text']['text']);
        $this->assertStringContainsString('(POST以外のリクエスト)', $payload['blocks'][3]['text']['text']);
        // クエリ文字列の機密は URL でもマスクされる
        $this->assertStringNotContainsString('pw-secret', json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function 長いボディは2000文字で切り詰める(): void
    {
        $request = Request::create('/api/test', 'POST', ['data' => str_repeat('a', 5000)]);

        $body = $this->callPrivate('formatBody', [$request]);

        $this->assertStringEndsWith('... (truncated)', $body);
        $this->assertLessThan(2100, mb_strlen($body));
    }

    #[Test]
    public function スタックトレースは指定行数に切り詰める(): void
    {
        $trace = $this->callPrivate('formatStackTrace', [new RuntimeException('boom'), 3]);

        $this->assertCount(3, explode("\n", $trace));
    }

    // =========================================================
    // URL のクエリのマスク
    // =========================================================

    #[Test]
    public function urlのクエリの機密フィールドはマスクし他は残す(): void
    {
        $request = Request::create('/api/test?password=pw-secret&page=2&nested[access_token]=tok-secret', 'GET');

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('pw-secret', $json);
        $this->assertStringNotContainsString('tok-secret', $json);
        $this->assertStringContainsString('page=2', $payload['blocks'][0]['text']['text']);
        $this->assertStringContainsString('MASKED', $payload['blocks'][0]['text']['text']);
    }

    #[Test]
    public function 機密名を含む派生キーもマスクする(): void
    {
        $request = Request::create('/api/test', 'POST', [
            'id_token' => 'idt-secret',
            'transfer_code' => 'trc-secret',
            'nonce' => 'nonce-secret',
            'new_password' => 'npw-secret',
            'keep' => 'ok',
        ]);

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $body = $payload['blocks'][3]['text']['text'];
        $this->assertStringNotContainsString('idt-secret', $body);
        $this->assertStringNotContainsString('trc-secret', $body);
        $this->assertStringNotContainsString('nonce-secret', $body);
        $this->assertStringNotContainsString('npw-secret', $body);
        $this->assertStringContainsString('"keep": "ok"', $body);
    }

    #[Test]
    public function 機密名を含むヘッダはマスクする(): void
    {
        $request = Request::create('/api/test', 'POST', [], [], [], [
            'HTTP_X_CLIENT_NONCE' => 'hdr-nonce-secret',
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $headers = (string) $this->callPrivate('formatHeaders', [$request]);

        $this->assertStringNotContainsString('hdr-nonce-secret', $headers);
        $this->assertStringContainsString('***MASKED***', $headers);
        $this->assertStringContainsString('application/json', $headers);
    }

    #[Test]
    public function 機密名のキーの値が配列でも中身ごとマスクする(): void
    {
        $request = Request::create('/api/test?password[]=pw-secret&token[a]=tok-secret', 'POST', ['secret' => ['x' => 'sec-secret']]);

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('pw-secret', $json);
        $this->assertStringNotContainsString('tok-secret', $json);
        $this->assertStringNotContainsString('sec-secret', $json);
    }

    #[Test]
    public function クエリが無いurlはそのまま載る(): void
    {
        $request = Request::create('/api/test', 'GET');

        /** @var array<string, mixed> $payload */
        $payload = $this->callPrivate('buildPayload', [new RuntimeException('boom'), $request, 10001, 'C123']);

        $this->assertStringContainsString('http://localhost/api/test`', $payload['blocks'][0]['text']['text']);
    }

    // =========================================================
    // notify: 送信
    // =========================================================

    private function enableSlack(): void
    {
        config(['security.slack_error_channel' => 'C123', 'security.slack_bot_token' => 'xoxb-dummy', 'security.slack_ignore_error_codes' => []]);
    }

    #[Test]
    public function 送信はbotトークンつきでslackのpostmessageに1回だけ出る(): void
    {
        Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
        $this->enableSlack();

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            return $request->url() === 'https://slack.com/api/chat.postMessage'
                && $request->hasHeader('Authorization', 'Bearer xoxb-dummy')
                && $request['channel'] === 'C123'
                && str_contains((string) $request['text'], '10001');
        });
    }

    #[Test]
    public function slackがokでないと返しても例外を出さず警告を残す(): void
    {
        Http::fake(['slack.com/*' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);
        $this->enableSlack();
        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context): bool => ($context['slack_error'] ?? null) === 'channel_not_found'
        );

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        Http::assertSentCount(1);
    }

    #[Test]
    public function httpエラーでも例外を出さず警告を残す(): void
    {
        Http::fake(['slack.com/*' => Http::response('error', 500)]);
        $this->enableSlack();
        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context): bool => ($context['status'] ?? null) === 500
        );

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        Http::assertSentCount(1);
    }

    #[Test]
    public function 接続できなくても例外を出さず警告を残す(): void
    {
        Http::fake(['slack.com/*' => fn () => throw new ConnectionException('timeout')]);
        $this->enableSlack();
        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context): bool => ($context['exception'] ?? null) === ConnectionException::class
        );

        (new SlackErrorNotifier)->notify(new RuntimeException('boom'), $this->postRequest(), 10001);

        // 例外が出ずにここへ戻ること。警告ログの 1 回は上の shouldReceive が終了時に検証する
        $this->addToAssertionCount(1);
    }
}
